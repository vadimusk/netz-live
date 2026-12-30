<?php

namespace KateMorley\Grid\Data;

use KateMorley\Grid\Database;

/**
 * Reads the day-ahead forecast of solar, both winds and the demand: from
 * ENTSO-E, where the operators file it, and from Energy-Charts
 * (https://api.energy-charts.info) when ENTSO-E cannot be read.
 *
 * The two are the same figures. Energy-Charts republishes the operators'
 * filing: compared over the week to 4 October 2026, the four series matched to
 * two or three megawatts on average, against levels of tens of gigawatts, as
 * long as ENTSO-E is asked for the control area rather than the DE-LU bidding
 * zone, which adds Luxembourg. So the estimate, calibrated on Energy-Charts'
 * copy, is unchanged by reading either. Energy-Charts was read alone until
 * that day, when its API refused every request for hours and the forecast
 * table ran down towards the end of the dashed line; ENTSO-E comes first now
 * because it is the source, takes two requests rather than four paced ones,
 * and leaves Energy-Charts' small allowance to the frequency and the carbon
 * intensity, which have no other source.
 *
 * Only the weather-driven sources are forecast among the generation, because
 * only they have a forecast worth having: coal and gas are dispatched to meet
 * the demand, and the estimate moves them from the demand forecast instead.
 *
 * The day-ahead forecast rather than the one revised through the day, which
 * this read until September 2026. The revised one should be the sharper, but
 * it failed in exactly the stalls the estimate exists for: on 24 September it
 * had returned nothing for solar or onshore wind for twelve hours while the
 * measurements stood two hours behind, so no estimate was drawn at all. The
 * day-ahead one is published the day before and is complete. Anchored to the
 * last confirmed quarter hour it came within 0.62GW of the generation at half
 * an hour, where the revised one, captured live earlier that month, came
 * within 0.67GW. And it is not rewritten afterwards — fetched again weeks
 * later it matches what was published to the rounding — so it could be
 * measured over every stored quarter hour rather than a few days of captures.
 *
 * The forecasts are kept in their own table rather than alongside the measured
 * quarter hours. Nothing here can overwrite a confirmed figure, which is the
 * point: a forecast is a different kind of number and is never allowed to
 * become part of the record.
 */
class Forecast {
  /** The generation columns written, which are also the types requested. */
  public const KEYS = [
    'solar',
    'wind_onshore',
    'wind_offshore'
  ];

  /**
   * The demand forecast's column. Named `demand` rather than `load` because
   * `load` is reserved in MariaDB and every statement naming it would need
   * quoting.
   */
  public const LOAD = 'demand';

  /** What Energy-Charts, and Entsoe::readForecasts, call the demand. */
  private const LOAD_TYPE = 'load';

  private const URL = 'https://api.energy-charts.info/v2/public_power_forecast';

  /**
   * The window read, in seconds either side of now.
   *
   * The past reaches back a day because the anchor the prediction is built on
   * is the newest confirmed quarter hour, which during an upstream stall can
   * be many hours old, and anchoring needs the forecast for that quarter hour
   * as well as for the ones being predicted. Older rows stay in the table for
   * as long as Database keeps them, so a longer stall is still covered.
   *
   * The future reaches twelve hours because the forecast is read only twice
   * an hour, and a few failed reads in a row should not leave the estimate
   * with nothing to run on.
   */
  private const PAST   = 24 * 60 * 60;
  private const FUTURE = 12 * 60 * 60;

  /**
   * The pause between one series and the next, in seconds.
   *
   * Energy-Charts allows two requests a minute from one address, with a burst
   * of four, and the carbon intensity has already spent one of the four by the
   * time this runs, with the frequency still to come. Four series back to back
   * was one too many: the fourth was refused, and the frequency after it. The
   * demand came fourth, which is why, while it was read as optional, the
   * forecast table held a demand on only a fraction of its rows. Spaced like
   * this the bucket refills as it goes, at the cost of a minute on the two
   * updates an hour that read the forecast.
   */
  private const PACE = 20;

  /**
   * Updates the forecast data.
   *
   * @param Database $database The database instance
   *
   * @throws DataException If the data was invalid
   */
  public static function update(Database $database): void {
    // The day-ahead forecast is published once a day, so reading it every
    // five minutes would spend the platforms' allowances for nothing. Twice
    // an hour is plenty.
    if (!Time::isHalfHourly(time())) {
      return;
    }

    $from = time() - self::PAST;
    $to   = time() + self::FUTURE;

    // said out loud, as the SMARD fallback is: a stand-in nobody notices is
    // how a source stays broken without anyone knowing
    try {
      $series = Entsoe::readForecasts($from, $to);

      // filled before the check, so a day-ahead type missing from the whole
      // window is filled rather than sent to Energy-Charts, which republishes
      // the same gap
      try {
        self::fillFromIntraday($series, $from);
      } catch (DataException $exception) {
        echo '(no intraday forecast: ' . $exception->getMessage() . ') ';
      }

      try {
        self::fillFromAreas($series, $from);
      } catch (DataException $exception) {
        echo '(no operator forecasts: ' . $exception->getMessage() . ') ';
      }

      $series = self::complete($series);
    } catch (DataException $exception) {
      echo '(Energy-Charts fallback: ' . $exception->getMessage() . ') ';

      $series = self::readEnergyCharts($from, $to);
    }

    // only quarter hours every series reaches are written, for the same
    // reason: a row is a set, and one missing a part is wrong rather than
    // incomplete
    $times = array_keys($series[self::LOAD_TYPE]);

    foreach (self::KEYS as $type) {
      $times = array_intersect($times, array_keys($series[$type]));
    }

    if (count($times) === 0) {
      throw new DataException('No quarter hours common to every series');
    }

    sort($times);

    $rows = [];

    foreach ($times as $time) {
      $row = [$time];

      foreach (self::KEYS as $type) {
        $row[] = $series[$type][$time];
      }

      $row[] = $series[self::LOAD_TYPE][$time];
      $rows[] = $row;
    }

    $database->updateForecasts(
      array_merge(self::KEYS, [self::LOAD]),
      $rows
    );
  }

  /**
   * Returns a set of series if every type came back with values.
   *
   * A type that came back empty fails the read, leaving the forecast already
   * stored to stand: written as zero, a missing solar series would be a midday
   * collapse, and a missing demand a grid that had stopped.
   *
   * @param array<string,array<string,float>> $series The series, by type
   *
   * @return array<string,array<string,float>>
   *
   * @throws DataException If a type has no values
   */
  private static function complete(array $series): array {
    foreach (array_merge(self::KEYS, [self::LOAD_TYPE]) as $type) {
      if (count($series[$type] ?? []) === 0) {
        throw new DataException('No forecast values for ' . $type);
      }
    }

    return $series;
  }

  /**
   * Fills the quarter hours up to now that the day-ahead forecast of solar or
   * wind leaves empty from the intraday one.
   *
   * The day-ahead forecast is the one the estimate is calibrated on, but the
   * operators do not always file it: on 24 October 2026 neither ENTSO-E nor
   * Energy-Charts, which republishes it, had solar or onshore wind for the
   * day, so the table held no row for it and no estimate was drawn at all.
   * The intraday forecast, revised through the day, was there for both. It is
   * read only when a quarter hour up to now is missing, so on an ordinary day,
   * when the day-ahead forecast is complete, nothing more is asked for; and
   * then it fills every gap the demand forecast spans, the hours ahead too,
   * since the next read is half an hour away and the estimate runs to now.
   *
   * @param array<string,array<string,float>> $series The series, by type,
   *                                                  modified in place
   * @param int                               $from   The start of the window
   *
   * @throws DataException If the intraday forecast could not be read
   */
  private static function fillFromIntraday(array &$series, int $from): void {
    $now    = Time::normaliseUnix(intdiv(time(), 900) * 900, 15);
    $gaps   = [];
    $behind = false;

    foreach (array_keys($series[self::LOAD_TYPE] ?? []) as $time) {
      foreach (self::KEYS as $type) {
        if (!isset($series[$type][$time])) {
          $gaps[$type][$time] = true;
          $behind = $behind || $time <= $now;
        }
      }
    }

    if (!$behind) {
      return;
    }

    $filled = [];

    foreach (Entsoe::readIntradayForecasts($from, time() + self::FUTURE) as $type => $values) {
      foreach ($values as $time => $value) {
        if (isset($gaps[$type][$time])) {
          $series[$type][$time] = $value;
          $filled[$time] = true;
        }
      }
    }

    echo '(' . count($filled) . ' quarter hours from the intraday forecast) ';
  }

  /**
   * Fills what the day-ahead and intraday forecasts of solar and wind still
   * leave empty from the four operators' own forecasts, estimating the share
   * of any operator that has not filed one.
   *
   * The country's forecast is the sum of the four operators', and one that
   * does not file leaves it empty: on 13 November 2026 Amprion filed neither
   * its day-ahead nor its intraday forecast of solar and onshore wind, the
   * other three did, and the band showed no estimate of the demand all night.
   * The demand is filled the same way, since an operator that files none of
   * it would leave nothing at all to estimate from. The missing operator is
   * taken at the share of the others' forecast it had over the window, which
   * is what Generation does with a silent operator's pumped storage.
   *
   * @param array<string,array<string,float>> $series The series, by type,
   *                                                  modified in place
   * @param int                               $from   The start of the window
   *
   * @throws DataException If the operators' forecasts could not be read
   */
  private static function fillFromAreas(array &$series, int $from): void {
    $types = array_merge(self::KEYS, [self::LOAD_TYPE]);

    // every quarter hour from the start of the window to now, or as far as
    // any series reaches beyond it, is looked for in every series, the
    // demand included, which the others' gaps were counted against before
    $end = time();

    foreach ($types as $type) {
      foreach (array_keys($series[$type] ?? []) as $time) {
        $end = max($end, strtotime(trim($time, '"') . ' UTC'));
      }
    }

    $missing = false;

    for ($at = intdiv($from + 899, 900) * 900; $at <= $end && !$missing; $at += 900) {
      $time = Time::normaliseUnix($at, 15);

      foreach ($types as $type) {
        if (!isset($series[$type][$time])) {
          $missing = true;
        }
      }
    }

    if (!$missing) {
      return;
    }

    $areas = Entsoe::readForecastsByDomain(
      array_map(fn ($area) => $area[0], Generation::AREAS),
      $from,
      time() + self::FUTURE,
      $failures
    );

    // an operator whose request failed has not said it files no forecast
    if (count($failures) !== 0) {
      throw new DataException(
        'Failed to read the forecasts of ' . implode(', ', array_keys($failures))
        . ' (' . implode(', ', array_unique($failures)) . ')'
      );
    }

    $filled    = [];
    $estimated = [];

    foreach ($types as $type) {
      // where an operator files this type at all: Amprion and TransnetBW
      // have no offshore wind, and are not estimated for it
      $filers = array_keys(array_filter(
        $areas,
        fn ($forecasts) => count($forecasts[$type] ?? []) !== 0
      ));

      $times = [];

      foreach ($filers as $name) {
        $times += $areas[$name][$type];
      }

      foreach (array_keys($times) as $time) {
        if (isset($series[$type][$time])) {
          continue;
        }

        $present = array_values(array_filter(
          $filers,
          fn ($name) => isset($areas[$name][$type][$time])
        ));

        $total = 0.0;

        foreach ($present as $name) {
          $total += $areas[$name][$type][$time];
        }

        $reported = $total;

        foreach (array_diff($filers, $present) as $name) {
          $total += self::share($areas, $name, $present, $type) * $reported;
          $estimated[$name] = true;
        }

        $series[$type][$time] = round($total, 3);
        $filled[$time]        = true;
      }
    }

    if (count($filled) !== 0) {
      echo '(' . count($filled) . ' quarter hours from the operators\' forecasts'
        . (count($estimated) === 0 ? '' : ', ' . implode(', ', array_keys($estimated)) . ' estimated')
        . ') ';
    }
  }

  /**
   * Returns an operator's forecast of a type as a share of others' over the
   * quarter hours all of them filed, or nought where there are none.
   *
   * @param array<string,array<string,array<string,float>>> $areas  The forecasts, by operator and type
   * @param string                                           $name   The operator
   * @param array<string>                                    $others The others
   * @param string                                           $type   The type
   */
  private static function share(array $areas, string $name, array $others, string $type): float {
    $own   = 0.0;
    $total = 0.0;

    foreach ($areas[$name][$type] as $time => $value) {
      $sum = 0.0;

      foreach ($others as $other) {
        if (!isset($areas[$other][$type][$time])) {
          continue 2;
        }

        $sum += $areas[$other][$type][$time];
      }

      $own   += $value;
      $total += $sum;
    }

    return $total > 0.05 ? $own / $total : 0.0;
  }

  /**
   * Reads every type from Energy-Charts, a type at a time (see PACE).
   *
   * @param int $from The start of the window
   * @param int $to   The end of the window
   *
   * @return array<string,array<string,float>>
   *
   * @throws DataException If the data was invalid
   */
  private static function readEnergyCharts(int $from, int $to): array {
    $series = [];

    foreach (array_merge(self::KEYS, [self::LOAD_TYPE]) as $index => $type) {
      if ($index > 0) {
        sleep(self::PACE);
      }

      $series[$type] = self::read($type, $from, $to);

      // checked as each arrives, so a type that fails spends no more of the
      // allowance on the ones after it
      if (count($series[$type]) === 0) {
        throw new DataException('No forecast values for ' . $type);
      }
    }

    return $series;
  }

  /**
   * Reads one type from Energy-Charts, returning an array mapping normalised
   * times to values in gigawatts.
   *
   * @param string $type The production type
   * @param int    $from The start of the window
   * @param int    $to   The end of the window
   *
   * @return array<string,float>
   *
   * @throws DataException If the data was invalid
   */
  private static function read(string $type, int $from, int $to): array {
    $rawData = @file_get_contents(self::URL . '?' . http_build_query([
      'country'         => 'de',
      'forecast_type'   => 'day-ahead',
      'production_type' => $type,
      'start'           => gmdate('Y-m-d\TH:i\Z', $from),
      'end'             => gmdate('Y-m-d\TH:i\Z', $to)
    ]));

    if ($rawData === false) {
      throw new DataException('Failed to read ' . $type);
    }

    $jsonData = json_decode($rawData, true);

    if (!is_array($jsonData) || !isset($jsonData['data']) || !is_array($jsonData['data'])) {
      throw new DataException('Missing forecast data for ' . $type);
    }

    $values = [];

    foreach ($jsonData['data'] as $row) {
      if (!is_array($row) || !isset($row['timestamp']) || !isset($row['values']) || !is_array($row['values'])) {
        continue;
      }

      // rows carry an ISO timestamp with its offset, and one value keyed by
      // the type; quarter hours the forecast does not reach are present but
      // empty
      $value   = reset($row['values']);
      $seconds = strtotime($row['timestamp']);

      if ($value === null || $value === false || (!is_int($value) && !is_float($value))
        || $seconds === false || $seconds % 900 !== 0
      ) {
        continue;
      }

      // reported in megawatts, stored as the gigawatts used everywhere else
      $values[Time::normaliseUnix($seconds, 15)] = round($value / 1000, 3);
    }

    return $values;
  }
}
