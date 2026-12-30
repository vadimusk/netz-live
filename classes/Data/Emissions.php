<?php

namespace KateMorley\Grid\Data;

use KateMorley\Grid\Database;

/**
 * Updates emissions data.
 *
 * The official carbon intensity comes from the Energy-Charts API
 * (https://api.energy-charts.info), run by Fraunhofer ISE. It is the only
 * figure here not published by SMARD, and it arrives around three hours after
 * the fact, where the generation it describes is barely an hour old.
 *
 * Rather than let the whole page wait for it, the quarter hours it hasn't
 * reached yet are filled in with a figure calculated from the generation mix,
 * and overwritten with the official one as soon as that arrives.
 */
class Emissions {
  public const KEYS = [
    'emissions'
  ];

  /**
   * Emission factors in grams of CO2 equivalent per kilowatt hour.
   *
   * These were calibrated by fitting the official series against SMARD's
   * generation mix over a fortnight, holding the renewables at zero and
   * keeping each factor within the range its technology can plausibly take.
   * The fitted values are direct combustion emissions rather than lifecycle
   * ones, which is what the official figures turn out to track: lignite at
   * 1074 and hard coal at 720 sit where the literature puts them, and the
   * high figure for other conventional sources reflects its make-up of blast
   * furnace and coke oven gases, which really are that carbon intense.
   *
   * Checked against the official series over 105 hours it had not been fitted
   * to, this reproduces it to a mean error of 7 g/kWh, with 99% of quarter
   * hours within 20 g/kWh, against values ranging from 111 to 718.
   */
  private const FACTORS = [
    'lignite'            => 1074,
    'hard_coal'          => 720,
    'gas'                => 340,
    'other_conventional' => 2000,
    'biomass'            => 400
  ];

  /**
   * A constant added to the emissions total, in gigawatts times grams per
   * kilowatt hour.
   *
   * SMARD's breakdown accounts for around 440 MW less generation than the
   * Energy-Charts one it is calibrated against, mostly oil and waste that
   * SMARD groups differently. This stands in for the emissions of that
   * missing sliver, which is close enough to constant to be treated as one.
   */
  private const OFFSET = 1.046;

  /**
   * The largest gap, in grams per kilowatt hour, allowed between an official
   * figure and the one calculated from the same quarter hour's mix before the
   * official one is treated as broken and the calculated figure kept instead.
   *
   * The calculated figure reproduces the official series to a mean error of 7
   * and 99% of quarter hours within 20 (see FACTORS), so a legitimate official
   * value never lands this far from it — even the still, dark evenings near 718
   * are tracked closely. But the source occasionally emits a figure that has no
   * relation to the mix at all: on 29 Aug 2026 it jumped from 125 to 622 while
   * the generation stayed almost pure solar and wind. At five times the 99th
   * percentile of the normal gap, this catches that without touching a real
   * value. The check is stateless and rerun every update, so the moment the
   * source serves a sane figure again it is written and stands.
   */
  private const IMPLAUSIBLE_DIVERGENCE = 100;

  /**
   * The columns making up the generation the intensity is measured against.
   *
   * Pumped storage is excluded, on both the generating and the consuming side,
   * because it returns power drawn from the grid rather than adding to it;
   * including it made the calculated figures noticeably worse.
   */
  private const DENOMINATOR = [
    'lignite',
    'hard_coal',
    'gas',
    'biomass',
    'solar',
    'wind_onshore',
    'wind_offshore',
    'hydro',
    'nuclear',
    'other_renewable',
    'other_conventional'
  ];

  /** The period read on most updates, in seconds. */
  private const PERIOD = 24 * 60 * 60;

  /**
   * The whole of the quarter-hourly table, read once a day, in seconds.
   *
   * Energy-Charts recalculates its figures as the generation behind them is
   * revised. On 11 November 2026, 108 of a month's stored quarter hours were
   * more than 3 g/kWh from the published figure, three of them by about 80.
   */
  private const LONG_PERIOD = 28 * 24 * 60 * 60;

  /**
   * The number of seconds to allow for connecting, and for each wait on the
   * answer, on most updates. PHP's own default is a minute, and from
   * 29 December 2026, with Energy-Charts not answering at all, every update
   * stood still for the whole of it before the pages were written.
   */
  private const TIMEOUT = 15;

  /** The same for the once-a-day read of the month, which takes longer. */
  private const LONG_TIMEOUT = 60;

  /**
   * Updates the emissions data.
   *
   * @param Database $database The database instance
   *
   * @throws DataException If the data was invalid
   */
  public static function update(Database $database): void {
    $official = [];
    $failure  = null;
    $period   = self::PERIOD;

    if (Time::isDaily(time())) {
      $period = self::LONG_PERIOD;

      echo '(month) ';
    }

    // the calculated figures are what stands in for the official ones when
    // they are late, so they mustn't depend on the official source being
    // reachable: if Energy-Charts is down, the quarter hours it hasn't
    // covered still get filled in from the mix, and the failure is reported
    // afterwards rather than instead
    try {
      $official = self::readOfficial($period);
    } catch (DataException $e) {
      $failure = $e;
    }

    if (count($official) !== 0) {
      $database->updateExisting(self::KEYS, array_values($official));
    }

    $discarded = $database->updateComputedEmissions(
      self::FACTORS,
      self::DENOMINATOR,
      self::OFFSET,
      count($official) === 0 ? null : max(array_keys($official)),
      self::IMPLAUSIBLE_DIVERGENCE
    );

    // the calculated figure has replaced an official one that bore no relation
    // to the mix; say so, the way the generation step reports a fallback
    if ($discarded !== 0) {
      echo '(discarded '
        . $discarded
        . ' implausible official value'
        . ($discarded === 1 ? '' : 's')
        . ') ';
    }

    if ($failure !== null) {
      throw $failure;
    }
  }

  /**
   * Calculates the carbon intensity of a generation mix, in grams of CO2
   * equivalent per kilowatt hour.
   *
   * This mirrors the SQL in Database::updateComputedEmissions, and the two
   * must agree: that one fills in the quarter hours the official figures
   * haven't reached, while this one is used for quarter hours that have no
   * measured mix at all, where the mix itself is predicted.
   *
   * @param array<string,mixed> $map A map from column to value
   */
  public static function calculate(array $map): float {
    $total = 0;

    foreach (self::DENOMINATOR as $column) {
      $total += (float)($map[$column] ?? 0);
    }

    if ($total <= 0) {
      return 0;
    }

    $emissions = self::OFFSET;

    foreach (self::FACTORS as $column => $factor) {
      $emissions += $factor * (float)($map[$column] ?? 0);
    }

    return round($emissions / $total);
  }

  /**
   * Reads the official emissions data, returning an array mapping normalised
   * times to rows.
   *
   * @param int $period How far back to read, in seconds
   *
   * @return array<string,array>
   *
   * @throws DataException If the data was invalid
   */
  private static function readOfficial(int $period): array {
    $rawData = @file_get_contents(sprintf(
      'https://api.energy-charts.info/co2eq?country=de&start=%s&end=%s',
      gmdate('Y-m-d\\TH:i\\Z', time() - $period),
      gmdate('Y-m-d\\TH:i\\Z', time())
    ), false, stream_context_create(['http' => [
      'timeout' => $period === self::PERIOD ? self::TIMEOUT : self::LONG_TIMEOUT
    ]]));

    if ($rawData === false) {
      throw new DataException('Failed to read data');
    }

    $jsonData = json_decode($rawData, true);

    if (
      !is_array($jsonData)
      || !isset($jsonData['unix_seconds']) || !is_array($jsonData['unix_seconds'])
      || !isset($jsonData['co2eq']) || !is_array($jsonData['co2eq'])
      || count($jsonData['unix_seconds']) !== count($jsonData['co2eq'])
    ) {
      throw new DataException('Missing data');
    }

    $data = [];

    foreach ($jsonData['unix_seconds'] as $index => $seconds) {
      $datum = self::getDatum($seconds, $jsonData['co2eq'][$index]);

      if ($datum !== null) {
        $data[$datum[0]] = $datum;
      }
    }

    return $data;
  }

  /**
   * Returns the datum for a data point, or null if the value is unavailable.
   *
   * @param mixed $seconds The Unix timestamp
   * @param mixed $value   The emissions value
   *
   * @throws DataException If the data was invalid
   */
  private static function getDatum(mixed $seconds, mixed $value): ?array {
    if (!is_int($seconds)) {
      throw new DataException('Invalid time: ' . $seconds);
    }

    if ($value === null) {
      return null;
    }

    if (!is_int($value) && !is_float($value)) {
      throw new DataException('Invalid emissions value: ' . $value);
    }

    return [Time::normaliseUnix($seconds, 15), $value];
  }
}
