<?php

namespace KateMorley\Grid\Data;

use KateMorley\Grid\Database;

/**
 * Updates generation and cross-border flow data from ENTSO-E
 * (https://transparency.entsoe.eu), summing the four German control areas,
 * with SMARD (https://www.smard.de), run by the Bundesnetzagentur, as the
 * fallback.
 */
class Generation {
  public const KEYS = [
    'lignite',
    'hard_coal',
    'gas',
    'biomass',
    'solar',
    'wind_onshore',
    'wind_offshore',
    'hydro',
    'nuclear',
    'pumped_generation',
    'pumped_consumption',
    'other_renewable',
    'other_conventional',
    'austria',
    'belgium',
    'czech_republic',
    'denmark',
    'france',
    'luxembourg',
    'netherlands',
    'norway',
    'poland',
    'sweden',
    'switzerland'
  ];

  // the two groups are written separately, because the flows are published
  // behind the generation and shouldn't hold it back
  private const GENERATION_COLUMNS = [
    'lignite',
    'hard_coal',
    'gas',
    'biomass',
    'solar',
    'wind_onshore',
    'wind_offshore',
    'hydro',
    'pumped_generation',
    'pumped_consumption',
    'other_renewable',
    'other_conventional',
    'estimated'
  ];

  private const TRANSFER_COLUMNS = [
    'austria',
    'belgium',
    'czech_republic',
    'denmark',
    'france',
    'luxembourg',
    'netherlands',
    'norway',
    'poland',
    'sweden',
    'switzerland'
  ];

  /**
   * Maps each generation column to its SMARD series ID.
   *
   * Nuclear power has a series of its own, which isn't read here: Germany shut
   * down its last reactors in April 2023, and SMARD stopped publishing weekly
   * files for it at the start of 2024, so asking for the current week would
   * fail. The historic import fills the column for the years it ran, and it
   * stays at zero from April 2023 onwards, which is the truth.
   */
  private const GENERATION_SERIES = [
    'lignite'            => 1223,
    'hard_coal'          => 4069,
    'gas'                => 4071,
    'biomass'            => 4066,
    'solar'              => 4068,
    'wind_onshore'       => 4067,
    'wind_offshore'      => 1225,
    'hydro'              => 1226,
    'pumped_generation'  => 4070,
    'other_renewable'    => 1228,
    'other_conventional' => 1227
  ];

  /**
   * The series ID for pumped storage consumption, which SMARD reports under
   * consumption rather than generation, as a positive figure.
   */
  private const PUMPED_CONSUMPTION_SERIES = 4387;

  /**
   * Maps each neighbouring grid to its SMARD export and import series IDs.
   *
   * Physical flows are used rather than the scheduled commercial exchanges.
   * Germany sits inside the Continental European synchronous grid, where power
   * reaches a buyer along whichever lines carry it, so a sale to one neighbour
   * can flow through another: over a day the two series agree on the country's
   * overall balance to within a few hundred megawatts, but disagree per
   * neighbour by a gigawatt or more, at times even in direction. Flows are what
   * actually happened, at the cost of being published a little later.
   */
  private const TRANSFER_SERIES = [
    'austria'        => [4740, 4884],
    'belgium'        => [4992, 4994],
    'czech_republic' => [4744, 4888],
    'denmark'        => [4736, 4880],
    'france'         => [4737, 4881],
    'luxembourg'     => [4738, 4882],
    'netherlands'    => [4739, 4883],
    'norway'         => [4988, 4990],
    'poland'         => [4741, 4885],
    'sweden'         => [4742, 4886],
    'switzerland'    => [4743, 4887]
  ];

  /**
   * Maps each generation column to the ENTSO-E production type codes that
   * make it up.
   *
   * ENTSO-E reports finer categories than SMARD does, so several of them add
   * up to one stored column: run-of-river and reservoir hydro are one figure
   * here, as are the four small conventional types. Summing them reproduces
   * SMARD's own series exactly, verified over four days of quarter hours.
   *
   * Nuclear is absent for the same reason it is absent from the SMARD map:
   * the last reactors shut down in April 2023, the column is filled for the
   * years they ran by the historic import, and zero from then on is the truth.
   */
  private const GENERATION_TYPES = [
    'lignite'            => ['B02'],
    'hard_coal'          => ['B05'],
    'gas'                => ['B04'],
    'biomass'            => ['B01'],
    'solar'              => ['B16'],
    'wind_onshore'       => ['B19'],
    'wind_offshore'      => ['B18'],
    'hydro'              => ['B11', 'B12'],
    'pumped_generation'  => ['B10'],
    'other_renewable'    => ['B09', 'B15'],
    'other_conventional' => ['B03', 'B06', 'B17', 'B20']
  ];

  /**
   * The production types that must be published before a quarter hour counts.
   *
   * The test is how fast a type moves, not how much of the mix it carries. A
   * type left out of this list is still shown: its last known figure is
   * carried forward and overwritten as soon as the real one arrives. So the
   * only thing a type needs to earn a place here is that carrying it forward
   * for a quarter hour would visibly misstate the mix.
   *
   * Measured over 2735 quarter hours, the mean change from one to the next:
   *
   *   solar          928 MW      hard coal       65 MW
   *   wind onshore   269 MW      hydro           37 MW
   *   pumped         234 MW      biomass         23 MW
   *   lignite        106 MW      other conv.     13 MW
   *   gas             99 MW
   *   wind offshore   96 MW
   *
   * Hydro and biomass sit twenty-five and forty times below solar. Holding
   * the whole page back until they arrive — which is what including them did,
   * for fifteen minutes at a stretch — costs far more than carrying them
   * forward, which is worth about 37 and 23 megawatts against the sixty
   * gigawatts on the page.
   */
  private const CORE_TYPES = [
    'B02', 'B04', 'B05', 'B10', 'B16', 'B18', 'B19'
  ];

  /**
   * Where and how far below the horizon the sun must be for an unpublished
   * solar reading to be taken as the zero it is.
   *
   * Solar is a core type because losing it in daylight would understate the
   * renewables badly, so a quarter hour without it is refused. After sunset it
   * is zero, and the operators do not always publish that zero — on the night
   * of 3 September they published wind, coal and gas through to midnight and
   * no solar at all, holding the site eight hours behind for want of a number
   * that could only have been nought.
   *
   * Darkness is computed rather than looked up, because the forecast that
   * could have answered stalls in the same outages the measurements do: that
   * night it stopped at the same hour. The sun does not.
   *
   * The sun has to be down at all four corners of the box around the country,
   * not at one of them, because which corner keeps the light longest moves
   * with the hour and the season: the west has the last of it in the evening
   * and the east the first of it in the morning, the north has the longer
   * days in summer and the south in winter. A single point in the north-west,
   * which is what this used to test, is right at dusk and backwards at dawn:
   * while it is still two degrees below the horizon, the sun already stands
   * about three to six degrees above Görlitz and Passau for most of the year.
   * The corners are rounded outwards, so any error leans towards daylight,
   * and wherever the sun is near the horizon it stands highest over one of
   * them.
   *
   * Two degrees below the horizon is well short of civil twilight, so nothing
   * that could still be generating is ever written off as night.
   */
  private const DARKNESS_CORNERS = [
    [55.1,  5.8],
    [55.1, 15.1],
    [47.2,  5.8],
    [47.2, 15.1]
  ];

  private const DARKNESS_ELEVATION = -2.0;

  /**
   * The four control areas Germany is divided into, each with its own
   * transmission system operator, keyed by that operator's name: the domain
   * ENTSO-E files it under, and the core types it publishes for every quarter
   * hour.
   *
   * The country is read as the sum of the four rather than as the total the
   * platform files for it, because the total is only complete once the last
   * of them has reported. From 10 November 2026 Amprion published nothing for
   * more than two days while the other three carried on, and the whole site
   * stood still with it. Summed this way the operators that report are shown
   * as they are, and what the others have not reported is estimated (see
   * MINIMUM_REPORTED and estimate()).
   *
   * Each four-way sum reproduces the platform's total for every production
   * type to the hundredth of a gigawatt, checked over 2627 quarter hours of
   * October and November 2026, once each operator's figures are carried
   * forward over the quarter hours it leaves out, as combine() already does
   * for the country.
   *
   * The core is CORE_TYPES less what an operator does not publish on every
   * quarter hour: Amprion and TransnetBW have no offshore wind, TransnetBW
   * and TenneT no lignite to speak of, TenneT leaves hard coal out of one
   * quarter hour in twenty, and every one of them but TransnetBW leaves
   * pumped storage out while it stands idle, which in the sum is the nought
   * it was.
   */
  public const AREAS = [
    '50Hertz'    => ['10YDE-VE-------2', ['B02', 'B04', 'B05', 'B16', 'B18', 'B19']],
    'Amprion'    => ['10YDE-RWENET---I', ['B02', 'B04', 'B05', 'B16', 'B19']],
    'TenneT'     => ['10YDE-EON------1', ['B04', 'B16', 'B18', 'B19']],
    'TransnetBW' => ['10YDE-ENBW-----N', ['B04', 'B05', 'B10', 'B16', 'B19']]
  ];

  /**
   * How long the anchored estimate of solar and wind takes to give way to the
   * forecast, in seconds.
   *
   * Moving the last reported figure by the forecast's change is best in the
   * first hours and the forecast itself is best after that, so the estimate
   * slides from the one to the other with this time constant. Over October
   * and November 2026 that put Amprion's onshore wind 0.17GW out an hour
   * after its last report and 0.42GW a day after, where holding the last
   * figure was 0.27GW and 2.08GW out.
   */
  private const FORECAST_HANDOVER = 6 * 60 * 60;

  /**
   * How many of the four operators must have reported a quarter hour in full
   * before it is written, the rest estimated.
   *
   * Three, at first, so that only one was ever estimated. But the operators
   * publish minutes apart and each type on its own, and one with a single
   * type a quarter hour late, beside another that had gone silent, held the
   * page back: in the early hours of 13 November 2026 TenneT's onshore wind
   * was a quarter hour behind while Amprion's gas was three hours behind,
   * and the newest quarter hour sat an hour old while two operators had
   * reported half an hour more. With two, the page keeps up with the faster
   * half; whatever an operator has reported of a quarter hour is used as it
   * stands, and only the types it has not are estimated.
   */
  private const MINIMUM_REPORTED = 2;

  /** The types estimated from the operator's own forecast. */
  private const FORECAST_KEYS = [
    'B16' => 'solar',
    'B18' => 'wind_offshore',
    'B19' => 'wind_onshore'
  ];

  /** The columns the core types are stored in, for the figures from SMARD. */  /** The columns the core types are stored in, for the figures from SMARD. */
  private const CORE_COLUMNS = [
    'lignite',
    'gas',
    'hard_coal',
    'pumped_generation',
    'solar',
    'wind_offshore',
    'wind_onshore'
  ];

  /** The production type reported as consumption for pumped storage. */
  private const PUMPED_CONSUMPTION_TYPE = 'B10';

  /**
   * Maps each neighbour to the German domain its border is drawn against, and
   * the neighbouring domains that make it up.
   *
   * Most borders belong to the control area, but the Nordic interconnectors
   * are drawn against the DE-LU bidding zone and return nothing at all when
   * asked for against the control area. Denmark is two bidding zones, whose
   * flows sum to the country's.
   *
   * The Netherlands is read against the bidding zone too, though it is filed
   * under both: its flows against the control area stopped at 17:45 UTC on
   * 27 December 2026, along with TenneT's generation, and those against the
   * bidding zone carried on. The two were identical on all 2592 quarter hours
   * of the 27 days before.
   */
  public const TRANSFER_DOMAINS = [
    'austria'        => [Entsoe::CONTROL_AREA, ['10YAT-APG------L']],
    'belgium'        => [Entsoe::CONTROL_AREA, ['10YBE----------2']],
    'czech_republic' => [Entsoe::CONTROL_AREA, ['10YCZ-CEPS-----N']],
    'denmark'        => [Entsoe::BIDDING_ZONE, ['10YDK-1--------W', '10YDK-2--------M']],
    'france'         => [Entsoe::CONTROL_AREA, ['10YFR-RTE------C']],
    'luxembourg'     => [Entsoe::CONTROL_AREA, ['10YLU-CEGEDEL-NQ']],
    'netherlands'    => [Entsoe::BIDDING_ZONE, ['10YNL----------L']],
    'norway'         => [Entsoe::BIDDING_ZONE, ['10YNO-2--------T']],
    'poland'         => [Entsoe::CONTROL_AREA, ['10YPL-AREA-----S']],
    'sweden'         => [Entsoe::BIDDING_ZONE, ['10Y1001A1001A47J']],
    'switzerland'    => [Entsoe::CONTROL_AREA, ['10YCH-SWISSGRIDZ']]
  ];

  /**
   * The most a single production type, and a single border, can carry, in
   * gigawatts. A figure beyond these is a fault in the source rather than
   * anything the grid did, and is treated as not published.
   *
   * SMARD serves such figures now and then. Its archive has the import from
   * Switzerland at 25,000 GW for an hour of 9 February 2015, and on
   * 10 November 2026 a flow across the Austrian border too large for its
   * column stopped every write of the fallback for an hour and a half.
   *
   * The whole country has never drawn much over 80 GW, and the busiest border
   * carries about 5, so the limits sit far above anything real.
   */
  public const MAXIMUM_GENERATION = 150.0;
  public const MAXIMUM_TRANSFER   = 20.0;

  /** The period read on most updates, in seconds. */
  private const PERIOD = 24 * 60 * 60;

  /**
   * The longer period read on the half-hourly updates, in seconds.
   *
   * The operators go on revising their figures after the first day, and a
   * quarter hour older than PERIOD was never read again, so the archive kept
   * whatever was published first. Re-reading 27 days on 24 September 2026
   * found 962 of 2589 stored quarter hours changed since: solar revised by
   * about 0.2GW on half the daylight quarter hours of every day, a day or two
   * after the fact, and hard coal held at 4.40GW for fifteen hours on
   * 10 September while the real figure ran between 3 and 5GW — a point
   * stretched across a stall, whose real replacement arrived too late to be
   * taken up. PERIOD was also the point past which a stall loses data for
   * good, and on 9 September the lag reached 23.3 hours of it.
   *
   * A week costs no more to read than a day — about five seconds either way,
   * the wait being on the platform rather than the payload — but there is no
   * need to ask for it every five minutes, so the ordinary updates keep to
   * the day and every sixth one, twice an hour, takes the week.
   */
  private const LONG_PERIOD = 7 * 24 * 60 * 60;

  /**
   * The whole of the quarter-hourly table, read once a day, in seconds.
   *
   * Some revisions arrive after the week has passed. On 11 November 2026 the
   * stored flow across the Austrian border differed from the published one on
   * 401 quarter hours between 14 October and 1 November, by up to 1.35 GW,
   * and onshore wind on 87 of 28 and 29 October, by up to 1.17 GW; nothing
   * newer than 1 November differed at all. Nobody needs those within the
   * half hour, so one read a day takes them up.
   */
  private const LONGEST_PERIOD = 28 * 24 * 60 * 60;

  /**
   * Updates the generation data.
   *
   * @param Database $database The database instance
   *
   * @throws DataException If the data was invalid
   */
  public static function update(Database $database): void {
    $from = time() - self::PERIOD;

    if (Time::isDaily(time())) {
      $from = time() - self::LONGEST_PERIOD;

      echo '(month) ';
    } elseif (Time::isHalfHourly(time())) {
      $from = time() - self::LONG_PERIOD;

      echo '(week) ';
    }

    // ENTSO-E is the fresher source, and also the one with a key that can
    // expire and a format that can change. SMARD carries the same figures
    // hours later, so falling back beats publishing nothing — but it is
    // written into the update log rather than passing silently, because a
    // fallback nobody notices is how the site ends up hours behind again.
    //
    // The generation and the flows fall back separately: a timeout among the
    // dozen flow requests used to throw away a generation already read, and
    // SMARD has no operator's figures to stand in with while one is silent.
    // SMARD is a file per series per week, so it is never asked for the
    // month, which would be over a hundred requests for revisions that can
    // wait a day.
    try {
      $generation = self::readGeneration($from);
    } catch (DataException $exception) {
      echo '(SMARD fallback: ' . $exception->getMessage() . ') ';

      $generation = self::readGenerationFromSmard(max($from, time() - self::LONG_PERIOD));
    }

    // the flows are written for the quarter hours the generation reaches.
    // They are published within minutes of each other and either can arrive
    // first, so letting the flows write a quarter hour of their own would
    // show a full set of cross-border figures against a generation mix of
    // nothing until the generation caught up a few minutes later.
    $database->updateGeneration(
      self::rows($generation, self::GENERATION_COLUMNS),
      self::GENERATION_COLUMNS,
      self::readTransfers($from, array_keys($generation)),
      self::TRANSFER_COLUMNS
    );
  }

  /**
   * Reads the generation series and returns an array mapping times to an array
   * mapping columns to values.
   *
   * @param int $from The earliest Unix timestamp of interest
   *
   * @return array<string,array<string,float>>
   *
   * @throws DataException If the data was invalid
   */
  private static function readGeneration(int $from): array {
    $areas = array_keys(self::AREAS);
    $read  = self::readAreas($areas, $from, AreaCache::load()['generation']);

    // an operator that has stopped needs its last report, and the day before
    // it, to be estimated from, and the others' figures for that day beside
    // it. Those are kept from one update to the next (see AreaCache), so this
    // reads further back only where they are not: on the first update, and
    // after an outage. An operator with no report at all is looked for over
    // the week.
    $needed = $from;

    foreach ($read as $area) {
      $covered = array_keys($area['covered']);

      $needed = min(
        $needed,
        count($covered) === 0
          ? time() - self::LONG_PERIOD
          : self::seconds(end($covered)) - 86400 - 900
      );
    }

    $needed  = max($needed, time() - self::LONGEST_PERIOD);
    $lacking = array_keys(array_filter($read, fn ($area) => $area['entry']['from'] > $needed));

    if (count($lacking) !== 0) {
      $read = array_replace($read, self::readAreas(
        $lacking,
        $needed,
        array_map(fn ($area) => $area['entry'], $read)
      ));
    }

    self::storeAreas($read);

    // the quarter hours of the period asked for that at least
    // MINIMUM_REPORTED of the four have reported
    $start  = gmdate('"Y-m-d H:i:s"', $from);
    $counts = [];

    foreach ($read as $area) {
      foreach (array_keys($area['covered']) as $time) {
        if ($time >= $start) {
          $counts[$time] = ($counts[$time] ?? 0) + 1;
        }
      }
    }

    $times = array_keys(array_filter(
      $counts,
      fn ($count) => $count >= self::MINIMUM_REPORTED
    ));

    sort($times);

    if (count($times) === 0) {
      throw new DataException('No quarter hour covered by two of the four operators');
    }

    // each operator's own figures, carried forward over the quarter hours it
    // leaves out, wherever it has reported
    $values = [];

    foreach ($read as $name => $area) {
      $values[$name] = self::areaValues($area, $times);
    }

    $estimated = self::estimateMissing($read, $values, $times);

    $data = [];
    $bits = array_flip(array_keys(self::AREAS));

    foreach ($times as $time) {
      $mask = 0;

      foreach (array_keys(self::AREAS) as $name) {
        if (isset($estimated[$name][$time])) {
          $mask |= 1 << $bits[$name];
        }
      }

      // a quarter hour whose missing operator has nothing to be estimated
      // from is left out rather than written short
      foreach (array_keys(self::AREAS) as $name) {
        if (!isset($values[$name]['B04'][$time])) {
          continue 2;
        }
      }

      foreach (self::GENERATION_TYPES as $column => $codes) {
        $total = 0.0;

        foreach (array_keys(self::AREAS) as $name) {
          foreach ($codes as $code) {
            $total += $values[$name][$code][$time] ?? 0.0;
          }
        }

        $data[$time][$column] = round($total, 3);
      }

      // consumption is stored as a negative value, so that adding it to
      // generation gives the net signed power of the pumped storage fleet
      $total = 0.0;

      foreach (array_keys(self::AREAS) as $name) {
        $total += $values[$name]['consumption'][$time] ?? 0.0;
      }

      $data[$time]['pumped_consumption'] = -round($total, 3);
      $data[$time]['estimated']          = $mask;
    }

    if (count($data) === 0) {
      throw new DataException('An operator has nothing to be estimated from');
    }

    return self::complete($data, self::GENERATION_COLUMNS);
  }

  /**
   * Reads control areas, returning for each its generation and consumption
   * series as Entsoe::readGeneration returns them, the quarter hours its core
   * types all reach, as a set, and the entry to store for it.
   *
   * An area whose request fails is returned as it was last read, so that it is
   * estimated from there like one that has not reported.
   *
   * @param array<string>       $names  The operators to read
   * @param int                 $from   The earliest Unix timestamp of interest
   * @param array<string,array> $stored The stored entries, by operator
   *
   * @return array<string,array{generation:array<string,array<string,float>>,consumption:array<string,array<string,float>>,covered:array<string,true>,entry:array}>
   *
   * @throws DataException If the data was invalid, or no area could be read
   */
  private static function readAreas(array $names, int $from, array $stored): array {
    $domains = [];

    foreach ($names as $name) {
      $domains[$name] = self::AREAS[$name][0];
    }

    $now   = time();
    $fresh = Entsoe::readGenerationByDomain($domains, $from, $now, $failures);

    // the platform drops a request now and then, as it did through most of
    // 10 November 2026, and one failure is worth a second try
    if (count($failures) !== 0) {
      echo '(retried: ' . self::describe($failures) . ') ';

      $fresh += Entsoe::readGenerationByDomain(
        array_intersect_key($domains, $failures),
        $from,
        $now,
        $failures
      );
    }

    if (count($fresh) === 0) {
      throw new DataException('No operator could be read: ' . self::describe($failures));
    }

    if (count($failures) !== 0) {
      echo '(as last read: ' . self::describe($failures) . ') ';
    }

    $read = [];

    foreach ($names as $name) {
      $entry = isset($fresh[$name])
        ? AreaCache::merge($stored[$name] ?? null, $fresh[$name], $from, $now)
        : $stored[$name] ?? ['from' => $now, 'to' => $now, 'series' => []];

      $area = ['entry' => $entry];

      foreach (['generation', 'consumption'] as $kind) {
        $area[$kind] = self::smoothed(
          self::checked($entry['series'][$kind] ?? [], 0, self::MAXIMUM_GENERATION)
        );
      }

      $area['generation'] = self::unzeroed($area['generation']);

      $area['generation']['B16'] ??= [];

      self::assumeDarkness($area['generation']['B16'], $entry['from']);

      $area['covered'] = self::intersection($area['generation'], self::AREAS[$name][1]);

      ksort($area['covered']);

      $read[$name]     = $area;
    }

    return $read;
  }

  /**
   * Stores what was read of the areas for the updates after this one: the
   * week, or for an operator silent for longer, from two days before its last
   * report, which is what it goes on being estimated from.
   *
   * @param array<string,array> $read The areas, as readAreas returns them
   */
  private static function storeAreas(array $read): void {
    $from = time() - self::LONG_PERIOD;

    foreach ($read as $area) {
      if (count($area['covered']) !== 0) {
        $from = min($from, self::seconds(array_key_last($area['covered'])) - 2 * 86400);
      }
    }

    AreaCache::store('generation', array_map(
      fn ($area) => AreaCache::trim($area['entry'], $from),
      $read
    ));
  }

  /**
   * Returns failed requests as text for the update log.
   *
   * @param array<string,string> $failures The reasons, by operator
   */
  private static function describe(array $failures): string {
    return implode(', ', array_map(
      fn ($name, $reason) => $name . ' ' . $reason,
      array_keys($failures),
      $failures
    ));
  }

  /**
   * Returns an operator's figures for the quarter hours it has reported, each
   * type carried forward over the quarter hours it leaves out, as an array
   * mapping each type, and 'consumption' for pumped storage drawing power, to
   * an array mapping times to gigawatts.
   *
   * @param array         $area  The operator's series, as readAreas returns
   * @param array<string> $times The times wanted, in order
   *
   * @return array<string,array<string,float>>
   */
  private static function areaValues(array $area, array $times): array {
    // the operator's own reports reach back before the quarter hours wanted,
    // and those are what an estimate is anchored to
    $all = array_unique(array_merge(array_keys($area['covered']), $times));

    sort($all);

    $series = $area['generation'];
    $series['consumption'] = $area['consumption'][self::PUMPED_CONSUMPTION_TYPE] ?? [];

    $values = [];

    foreach ($series as $type => $points) {
      $last = 0.0;

      foreach ($all as $time) {
        if (isset($points[$time])) {
          $last = $points[$time];
        }

        if (isset($area['covered'][$time])) {
          $values[$type][$time] = $last;
        }
      }
    }

    return $values;
  }

  /**
   * Estimates what the operators have not reported of the quarter hours the
   * others have, writing the estimates into the values and returning the
   * quarter hours estimated, by operator.
   *
   * Each type is estimated by whichever way was closest over October and
   * November 2026, tried on every operator from every third hour, at reaches
   * from one hour to two days:
   *
   * - **Solar and wind** follow the operator's own day-ahead forecast, which
   *   it goes on filing while its actual figures are missing (FORECAST_HANDOVER).
   * - **Gas** moves in proportion to the gas of the others, since it is
   *   run to the market across the whole country: at two days, 0.98GW out for
   *   Amprion against 1.25GW held.
   * - **Pumped storage** takes the share of the others' it had over the
   *   day before, since all four fleets follow the same price: 0.2GW out
   *   against 0.3GW held.
   * - **Everything else** — lignite, coal, biomass, hydro and the small
   *   types — is held at its last report, which beat every alternative tried.
   *
   * Summed over the operator's whole mix, that was 0.5GW out after an hour,
   * 1.3GW after a day and 1.8GW after two, against 0.6, 1.8 and 2.3GW for
   * holding everything, in a country generating 50 to 70GW.
   *
   * @param array                                            $read   The series, as readAreas returns them
   * @param array<string,array<string,array<string,float>>> $values The values, as areaValues returns them, filled in
   * @param array<string>                                    $times  The times, in order
   *
   * @return array<string,array<string,true>>
   */
  private static function estimateMissing(array $read, array &$values, array $times): array {
    $estimated = [];

    // every operator's forecast, read once and only when something is to be
    // estimated: the missing operator's own, and the others' to stand in for
    // it where it has filed none. From a day before the earliest report
    // anything is estimated from, which is the day a share is taken over
    $first = null;

    foreach ($read as $area) {
      foreach ($times as $time) {
        if (!isset($area['covered'][$time])) {
          $before = array_filter(
            array_keys($area['covered']),
            fn ($reported) => $reported < $time
          );

          $anchor = count($before) === 0 ? $time : max($before);
          $first  = $first === null ? $anchor : min($first, $anchor);

          break;
        }
      }
    }

    $forecasts = $first === null
      ? []
      : self::readAreaForecasts(self::seconds($first) - 86400, self::seconds(end($times)) + 900);

    foreach ($read as $name => $area) {
      $missing = array_values(array_filter(
        $times,
        fn ($time) => !isset($area['covered'][$time])
      ));

      $reported = array_keys($area['covered']);

      sort($reported);

      if (count($missing) === 0 || count($reported) === 0) {
        continue;
      }

      $index  = 0;
      $anchor = null;

      foreach ($missing as $time) {
        while ($index < count($reported) && $reported[$index] < $time) {
          $anchor = $reported[$index ++];
        }

        // nothing reported before it, so nothing to estimate from
        if ($anchor === null) {
          continue;
        }

        foreach (array_keys($values[$name]) as $type) {
          // what the operator has reported of the quarter hour stands as
          // reported, and only the rest is estimated
          $reportedValue = $type === 'consumption'
            ? ($area['consumption'][self::PUMPED_CONSUMPTION_TYPE][$time] ?? null)
            : ($area['generation'][$type][$time] ?? null);

          $values[$name][$type][$time] = $reportedValue ?? self::estimate(
            $name,
            $type,
            $anchor,
            $time,
            $values,
            $forecasts,
            $read
          );
        }

        $estimated[$name][$time] = true;
      }

      // said every time, as the fallbacks are: an estimate nobody notices
      // is how an operator's silence goes unseen
      if (isset($estimated[$name])) {
        echo '(' . $name . ' estimated after '
          . gmdate('d.m. H:i', self::seconds($anchor))
          . ' UTC) ';
      }
    }

    return $estimated;
  }

  /**
   * Returns every operator's solar and wind forecasts, as
   * Entsoe::readForecastsByDomain does, from what is stored where that covers
   * the period, and read again on the half hour, since one can be filed late.
   *
   * @param int $from The earliest Unix timestamp of interest
   * @param int $to   The latest Unix timestamp of interest
   *
   * @return array<string,array<string,array<string,float>>>
   */
  private static function readAreaForecasts(int $from, int $to): array {
    $from    = max($from, time() - self::LONGEST_PERIOD);
    $entries = AreaCache::load()['forecasts'];
    $wanted  = [];

    foreach (self::AREAS as $name => $area) {
      if (
        Time::isHalfHourly(time())
        || !isset($entries[$name])
        || $entries[$name]['from'] > $from
        || $entries[$name]['to'] < $to
      ) {
        $wanted[$name] = $area[0];
      }
    }

    if (count($wanted) !== 0) {
      // an hour ahead, so that the updates before the next half hour find
      // the quarter hours that arrive by then already covered
      $end      = time() + 3600;
      $failures = [];

      try {
        $fresh = Entsoe::readForecastsByDomain($wanted, $from, $end, $failures, false);
      } catch (DataException $exception) {
        $fresh = [];

        echo '(operator forecasts unavailable: ' . $exception->getMessage() . ') ';
      }

      if (count($failures) !== 0) {
        echo '(forecasts as last read: ' . self::describe($failures) . ') ';
      }

      foreach ($fresh as $name => $series) {
        $entries[$name] = AreaCache::trim(
          AreaCache::merge($entries[$name] ?? null, ['forecast' => $series], $from, $end),
          $from
        );
      }

      AreaCache::store('forecasts', $entries);
    }

    return array_map(fn ($entry) => $entry['series']['forecast'] ?? [], $entries);
  }

  /**
   * Returns the estimate of one type for one operator at one time.
   *
   * @param string                                           $name      The operator
   * @param string                                           $type      The type, or 'consumption'
   * @param string                                           $anchor    The operator's last report before the time
   * @param string                                           $time      The time
   * @param array<string,array<string,array<string,float>>> $values    Every operator's values
   * @param array<string,array<string,array<string,float>>> $forecasts Every operator's forecasts
   * @param array                                            $read      Every operator's series, as readAreas returns them
   */
  private static function estimate(
    string $name,
    string $type,
    string $anchor,
    string $time,
    array  $values,
    array  $forecasts,
    array  $read
  ): float {
    $last = $values[$name][$type][$anchor] ?? 0.0;

    if (isset(self::FORECAST_KEYS[$type])) {
      $forecast = self::forecastFor($forecasts, $name, self::FORECAST_KEYS[$type], $anchor, $time);

      if (isset($forecast[$time], $forecast[$anchor])) {
        $weight = exp(-(self::seconds($time) - self::seconds($anchor)) / self::FORECAST_HANDOVER);

        return max(0.0, round(
          $weight * ($last + $forecast[$time] - $forecast[$anchor])
            + (1 - $weight) * $forecast[$time],
          3
        ));
      }

      return $type === 'B16' && self::isDark(self::seconds($time)) ? 0.0 : $last;
    }

    // the other operators that have reported the quarter hour in full, the
    // same ones at the anchor, so that a second operator still missing
    // counts on neither side of the comparison
    $reporting = array_filter(
      array_keys($values),
      fn ($other) => $other !== $name && isset($read[$other]['covered'][$time])
    );

    $others = function (string $at) use ($type, $values, $reporting): float {
      $total = 0.0;

      foreach ($reporting as $other) {
        $total += $values[$other][$type][$at] ?? 0.0;
      }

      return $total;
    };

    if ($type === 'B04') {
      $then = $others($anchor);

      return $then > 0.05 ? round($last * $others($time) / $then, 3) : $last;
    }

    if ($type === self::PUMPED_CONSUMPTION_TYPE || $type === 'consumption') {
      // the same for every quarter hour estimated from one anchor
      static $shares = [];

      $key = $name . $type . $anchor . implode(',', $reporting);

      if (!isset($shares[$key])) {
        $own   = 0.0;
        $total = 0.0;
        $start = gmdate('"Y-m-d H:i:s"', self::seconds($anchor) - 86400);

        foreach ($values[$name][$type] as $at => $value) {
          if ($at <= $anchor && $at > $start) {
            $own   += $value;
            $total += $others($at);
          }
        }

        $shares[$key] = $total > 0.05 ? $own / $total : null;
      }

      return $shares[$key] === null ? $last : round($shares[$key] * $others($time), 3);
    }

    return $last;
  }

  /**
   * Returns the forecast an operator's solar or wind is estimated from: its
   * own where it covers both the anchor and the quarter hour, and otherwise
   * the others' forecast scaled by the share of it the operator's own came
   * to over the window.
   *
   * An operator that stops reporting can stop filing forecasts too: on
   * 13 November 2026 Amprion filed none for solar or onshore wind. Measured
   * over a month, its forecast taken as that share of the others' was 0.32GW
   * out for solar and 1.06GW for onshore wind, against levels of 1.2 and
   * 3.4GW: rough, but it moves with the weather where holding the last
   * report does not.
   *
   * @param array<string,array<string,array<string,float>>> $forecasts Every operator's forecasts
   * @param string                                           $name      The operator
   * @param string                                           $key       The forecast's key
   * @param string                                           $anchor    The anchor
   * @param string                                           $time      The quarter hour estimated
   *
   * @return array<string,float>
   */
  private static function forecastFor(
    array  $forecasts,
    string $name,
    string $key,
    string $anchor,
    string $time
  ): array {
    $own = $forecasts[$name][$key] ?? [];

    if (isset($own[$time], $own[$anchor])) {
      return $own;
    }

    static $proxies = [];

    $cache = $name . $key;

    if (isset($proxies[$cache])) {
      return $proxies[$cache];
    }

    $others = array_filter(
      array_keys($forecasts),
      fn ($other) => $other !== $name && count($forecasts[$other][$key] ?? []) !== 0
    );

    $sums = [];

    foreach ($forecasts[$others ? reset($others) : $name][$key] ?? [] as $at => $unused) {
      $sum = 0.0;

      foreach ($others as $other) {
        if (!isset($forecasts[$other][$key][$at])) {
          continue 2;
        }

        $sum += $forecasts[$other][$key][$at];
      }

      $sums[$at] = $sum;
    }

    $mine  = 0.0;
    $total = 0.0;

    foreach ($own as $at => $value) {
      if (isset($sums[$at])) {
        $mine  += $value;
        $total += $sums[$at];
      }
    }

    // an operator that has never filed this type has no share of it, and
    // nothing to stand in for
    $proxies[$cache] = $total > 0.05
      ? array_map(fn ($sum) => $sum * $mine / $total, $sums)
      : [];

    return $proxies[$cache];
  }

  /**
   * Returns a normalised time as a Unix timestamp.
   *
   * @param string $time The time, quoted as the database takes it
   */
  private static function seconds(string $time): int {
    static $seconds = [];

    return $seconds[$time] ??= strtotime(trim($time, '"') . ' UTC');
  }

  /**
   * Reads the generation series from SMARD.
   *
   * Kept as the fallback for the days ENTSO-E cannot be reached: it carries
   * the same figures, arriving hours later, which beats carrying none.
   *
   * Held to the quarter hours the core series all reach, as the figures from
   * ENTSO-E are. This used to take every quarter hour any series reached and
   * carry the rest forward to it, and on 10 November 2026 Amprion stopped
   * publishing at 08:30 while offshore wind, which it has none of, went on:
   * forty quarter hours were written as the 08:30 mix repeated, solar at
   * 5.69 GW into the night, with only offshore wind moving.
   *
   * @param int $from The earliest Unix timestamp of interest
   *
   * @return array<string,array<string,float>>
   *
   * @throws DataException If the data was invalid
   */
  private static function readGenerationFromSmard(int $from): array {
    $series = self::checked(
      Smard::read(
        array_merge(
          array_values(self::GENERATION_SERIES),
          [self::PUMPED_CONSUMPTION_SERIES]
        ),
        $from
      ),
      0,
      self::MAXIMUM_GENERATION
    );

    self::assumeDarkness($series[self::GENERATION_SERIES['solar']], $from);

    $times = self::coveredTimes($series, array_map(
      fn ($column) => self::GENERATION_SERIES[$column],
      self::CORE_COLUMNS
    ));

    $data = [];

    foreach (self::GENERATION_SERIES as $column => $id) {
      self::carryForward($data, $column, $series[$id], $times);
    }

    self::carryForward(
      $data,
      'pumped_consumption',
      array_map(fn ($value) => -$value, $series[self::PUMPED_CONSUMPTION_SERIES]),
      $times
    );

    // SMARD carries the country whole, so nothing in it is estimated, and a
    // quarter hour estimated earlier is marked as reported once it arrives
    foreach (array_keys($data) as $time) {
      $data[$time]['estimated'] = 0;
    }

    return self::complete($data, self::GENERATION_COLUMNS);
  }

  /**
   * Fills in an unpublished solar reading as zero for the quarter hours the
   * sun is below the horizon, so that a missing nought does not hold the rest
   * of the mix back.
   *
   * Only ever writes a zero, and only where the sun cannot be shining: a
   * quarter hour in daylight with no solar reading is refused exactly as
   * before.
   *
   * @param array<string,float> $solar The solar series, modified in place
   * @param int                 $from  The start of the period being read
   */
  private static function assumeDarkness(array &$solar, int $from): void {
    $start = intdiv($from, 900) * 900;
    $end   = intdiv(time(), 900) * 900;

    for ($time = $start; $time <= $end; $time += 900) {
      if (!self::isDark($time)) {
        continue;
      }

      $key = '"' . gmdate('Y-m-d H:i:s', $time) . '"';

      if (!isset($solar[$key])) {
        $solar[$key] = 0.0;
      }
    }
  }

  /**
   * Returns whether the sun is below DARKNESS_ELEVATION at every one of the
   * DARKNESS_CORNERS, using the usual approximation of the solar position:
   * good to a fraction of a degree, which against a two-degree margin is
   * ample.
   *
   * @param int $time The Unix timestamp
   */
  private static function isDark(int $time): bool {
    $day      = (int)gmdate('z', $time) + 1;
    $fraction = 2 * M_PI / 365 * ($day - 1 + ((int)gmdate('G', $time) - 12) / 24);

    // the equation of time, in minutes, and the declination, in radians, are
    // the same wherever the sun is seen from; only the hour angle and the
    // latitude differ between the corners
    $equation = 229.18 * (0.000075
      + 0.001868 * cos($fraction) - 0.032077 * sin($fraction)
      - 0.014615 * cos(2 * $fraction) - 0.040849 * sin(2 * $fraction));

    $declination = 0.006918
      - 0.399912 * cos($fraction) + 0.070257 * sin($fraction)
      - 0.006758 * cos(2 * $fraction) + 0.000907 * sin(2 * $fraction)
      - 0.002697 * cos(3 * $fraction) + 0.001480 * sin(3 * $fraction);

    $minutes = (int)gmdate('G', $time) * 60 + (int)gmdate('i', $time);

    foreach (self::DARKNESS_CORNERS as list($latitude, $longitude)) {
      $hourAngle = deg2rad(($minutes + $equation + 4 * $longitude) / 4 - 180);

      $elevation = rad2deg(asin(
        sin(deg2rad($latitude)) * sin($declination)
        + cos(deg2rad($latitude)) * cos($declination) * cos($hourAngle)
      ));

      // one corner where the sun is not yet that far down rules it out
      if ($elevation >= self::DARKNESS_ELEVATION) {
        return false;
      }
    }

    return true;
  }

  /**
   * Returns the times every one of a set of production types reaches.
   *
   * A quarter hour is only worth writing once the whole core mix covers it:
   * an intersection rather than a union, so that a row is never assembled by
   * carrying one type forward past the point where the rest of them stop.
   *
   * @param array<string,array<string,float>> $series The series by type
   * @param array<string>                     $codes  The types to require
   *
   * @return array<string>
   */
  private static function coveredTimes(array $series, array $codes): array {
    $times = self::intersection($series, $codes);

    if (count($times) === 0) {
      throw new DataException('No quarter hour covered by every core type');
    }

    return array_keys($times);
  }

  /**
   * Returns the times every one of a set of production types reaches, as a
   * set in order, empty where there are none.
   *
   * @param array<string,array<string,float>> $series The series by type
   * @param array<string>                     $codes  The types to require
   *
   * @return array<string,true>
   */
  private static function intersection(array $series, array $codes): array {
    $times = null;

    foreach ($codes as $code) {
      $values = $series[$code] ?? [];
      $times  = ($times === null)
        ? $values
        : array_intersect_key($times, $values);
    }

    $times = array_map(fn () => true, $times ?? []);

    ksort($times);

    return $times;
  }

  /**
   * Sums a set of production types into one column's series.
   *
   * Each type is carried forward independently before the sum, because they
   * are published as curve type A03 and reach different distances: a type
   * that has not been published yet counts as nothing, which is what it
   * contributed, and one that simply held steady keeps its last figure.
   *
   * @param array<string,array<string,float>> $series The series by type
   * @param array<string>                     $codes  The types to sum
   * @param array<string>                     $times  The times to fill
   *
   * @return array<string,float>
   */
  private static function combine(array $series, array $codes, array $times): array {
    $totals = array_fill_keys($times, 0.0);

    foreach ($codes as $code) {
      $last = 0.0;

      foreach ($times as $time) {
        if (isset($series[$code][$time])) {
          $last = $series[$code][$time];
        }

        $totals[$time] += $last;
      }
    }

    // rounded once, after the sum: rounding the parts first drifts from the
    // figure the Bundesnetzagentur publishes for the whole
    return array_map(fn ($value) => round($value, 3), $totals);
  }

  /**
   * Reads the flows across each border, returning for each the rows to write:
   * a time and the net import, positive when Germany is drawing power.
   *
   * Every border stands on its own. They used to be written only where all of
   * them were known, so when the Dutch flows stopped on 27 December 2026 the
   * newest quarter hours showed no trade with anyone, and one failed request
   * of the twenty-four could lose the generation read beside them. A border
   * neither source has read is left out, and keeps what
   * Database::updateGeneration gives it.
   *
   * @param int           $from  The earliest Unix timestamp of interest
   * @param array<string> $times The quarter hours the generation reaches
   *
   * @return array<string,array<array{0:string,1:float}>>
   */
  private static function readTransfers(int $from, array $times): array {
    $flows = [];

    try {
      $flows = self::checked(
        Entsoe::readFlows(self::TRANSFER_DOMAINS, $from, null, true),
        -self::MAXIMUM_TRANSFER,
        self::MAXIMUM_TRANSFER
      );
    } catch (DataException $exception) {
      echo '(flows unreadable: ' . $exception->getMessage() . ') ';
    }

    sort($times);

    $rows = [];

    // carried forward to the newest quarter hour, which the flows reach a
    // little after the generation
    foreach ($flows as $column => $values) {
      $rows[$column] = self::transferRows($values, $times);
    }

    $rows    = array_filter($rows);
    $missing = array_values(array_diff(self::TRANSFER_COLUMNS, array_keys($rows)));

    if (count($missing) === 0) {
      return $rows;
    }

    echo '(SMARD fallback for flows: ' . implode(', ', $missing) . ') ';

    try {
      $flows = self::readTransfersFromSmard($missing, max($from, time() - self::LONG_PERIOD));
    } catch (DataException $exception) {
      echo '(flows held: ' . $exception->getMessage() . ') ';

      return $rows;
    }

    // not carried past its last figure here: SMARD can be hours behind what
    // is already stored, which should not be overwritten with it
    foreach ($flows as $column => $values) {
      $last = count($values) === 0 ? '' : max(array_keys($values));

      $rows[$column] = self::transferRows(
        $values,
        array_filter($times, fn ($time) => $time <= $last)
      );
    }

    $rows = array_filter($rows);
    $held = array_diff($missing, array_keys($rows));

    if (count($held) !== 0) {
      echo '(flows held: ' . implode(', ', $held) . ') ';
    }

    return $rows;
  }

  /**
   * Returns the rows to write for a border, its flow carried forward over the
   * quarter hours it leaves out.
   *
   * @param array<string,float> $values The flow, by time
   * @param array<string>       $times  The quarter hours wanted, in order
   *
   * @return array<array{0:string,1:float}>
   */
  private static function transferRows(array $values, array $times): array {
    $data = [];

    self::carryForward($data, 'flow', $values, $times);

    return self::rows($data, ['flow']);
  }

  /**
   * Reads the flow series from SMARD, as the fallback, returning the net
   * import by border and time.
   *
   * @param array<string> $columns The borders to read
   * @param int           $from    The earliest Unix timestamp of interest
   *
   * @return array<string,array<string,float>>
   *
   * @throws DataException If the data was invalid
   */
  private static function readTransfersFromSmard(array $columns, int $from): array {
    $wanted = array_intersect_key(self::TRANSFER_SERIES, array_flip($columns));

    $series = self::checked(
      Smard::read(array_merge(...array_values($wanted)), $from, partial: true),
      -self::MAXIMUM_TRANSFER,
      self::MAXIMUM_TRANSFER
    );

    $flows = [];

    // SMARD reports exports as positive values and imports as negative ones,
    // both from Germany's point of view, so negating their sum gives the net
    // import: positive when Germany is drawing power from a neighbour
    foreach ($wanted as $column => list($export, $import)) {
      $flows[$column] = [];

      foreach ($series[$export] as $time => $value) {
        if (isset($series[$import][$time])) {
          $flows[$column][$time] = round(-($value + $series[$import][$time]), 3);
        }
      }
    }

    return $flows;
  }

  /**
   * Returns a set of series without the wind figures that fall to exactly
   * nought straight from a working level, noting in the update log how many
   * there were.
   *
   * A fleet of thousands of turbines does not stop to the watt in a quarter
   * hour, and it does not take a submission fault long to show this shape:
   * TenneT filed its offshore wind as nought at 08:15 UTC on 12 November 2026
   * between 6.6 and 6.8GW, and again from 02:15 on 13 November, after 5.2GW,
   * for as long as it had reported. The first lay between two good values and
   * was caught as a spike; the second was at the newest end, where a spike
   * has nothing after it to be judged by. A nought straight after more than
   * half a gigawatt, and every nought after it, is taken as unreported, so
   * that the operator's wind is estimated instead. Over the month before,
   * the noughts that came after calmer figures, 93 of them, were all left be.
   *
   * @param array<string,array<string,float>> $series The series by type
   *
   * @return array<string,array<string,float>>
   */
  private static function unzeroed(array $series): array {
    $dropped = 0;

    foreach (['B18', 'B19'] as $type) {
      if (!isset($series[$type])) {
        continue;
      }

      ksort($series[$type]);

      $previous = null;

      foreach ($series[$type] as $time => $value) {
        if ($value <= 0.001 && $previous !== null && $previous > 0.5) {
          unset($series[$type][$time]);
          $dropped ++;

          continue;
        }

        $previous = $value;
      }
    }

    if ($dropped !== 0) {
      echo '(dropped ' . $dropped . ' sudden nought' . ($dropped === 1 ? '' : 's') . ' in the wind) ';
    }

    return $series;
  }

  /**
   * Returns a set of series with each isolated spike replaced by the mean of
   * the quarter hours either side, noting in the update log how many there
   * were.
   *
   * A spike is a single value far from both its neighbours, on the same side
   * of both, while they agree with each other: the shape of a submission
   * fault rather than of anything a power station or the weather does. On
   * 12 November 2026 TenneT filed its offshore wind as nought for the quarter
   * hour of 08:15 UTC between 6.64 and 6.76GW, and the page showed the
   * country's offshore wind falling from 7.4GW to 0.8 and back. Over the
   * month before, across every type of every operator, that was the only
   * value of this shape.
   *
   * It is replaced rather than dropped, because a core type left out would
   * hold the whole operator back for that quarter hour. The newest value has
   * no neighbour after it to be judged by, so a spike there stands until the
   * next quarter hour arrives.
   *
   * @param array<string,array<string,float>> $series The series by type
   *
   * @return array<string,array<string,float>>
   */
  private static function smoothed(array $series): array {
    $replaced = 0;

    foreach ($series as $type => $values) {
      ksort($values);

      $times = array_keys($values);

      for ($index = 1; $index < count($times) - 1; $index ++) {
        $before = $values[$times[$index - 1]];
        $value  = $values[$times[$index]];
        $after  = $values[$times[$index + 1]];

        // half the larger neighbour, and never under a gigawatt, so that the
        // ordinary swings of small or idle types are left alone
        $limit = max(1.0, max($before, $after) / 2);

        if (
          abs($value - $before) > $limit
          && abs($value - $after) > $limit
          && ($value - $before) * ($value - $after) > 0
          && abs($before - $after) < $limit / 2
        ) {
          $series[$type][$times[$index]] = round(($before + $after) / 2, 3);
          $replaced ++;
        }
      }
    }

    if ($replaced !== 0) {
      echo '(replaced ' . $replaced . ' isolated spike' . ($replaced === 1 ? '' : 's') . ') ';
    }

    return $series;
  }

  /**
   * Returns a set of series without the values outside a range, noting in
   * the update log how many there were.
   *
   * @param array<int|string,array<string,float>> $series  The series
   * @param float                                 $minimum The least a value can be
   * @param float                                 $maximum The most a value can be
   *
   * @return array<int|string,array<string,float>>
   */
  private static function checked(
    array $series,
    float $minimum,
    float $maximum
  ): array {
    $discarded = 0;
    $series    = self::plausible($series, $minimum, $maximum, $discarded);

    if ($discarded !== 0) {
      echo '(discarded '
        . $discarded
        . ' impossible value'
        . ($discarded === 1 ? '' : 's')
        . ') ';
    }

    return $series;
  }

  /**
   * Returns a set of series without the values outside a range.
   *
   * A value left out is one the source has not published, as far as the rest
   * of the update can tell: a core type holds its quarter hour back, and
   * anything else carries its last figure forward.
   *
   * @param array<int|string,array<int|string,float>> $series    The series
   * @param float                                     $minimum   The least a value can be
   * @param float                                     $maximum   The most a value can be
   * @param int                                       $discarded Raised by the number left out
   *
   * @return array<int|string,array<int|string,float>>
   */
  public static function plausible(
    array $series,
    float $minimum,
    float $maximum,
    int   &$discarded = 0
  ): array {
    foreach ($series as $key => $values) {
      foreach ($values as $time => $value) {
        if ($value < $minimum || $value > $maximum) {
          unset($series[$key][$time]);

          $discarded ++;
        }
      }
    }

    return $series;
  }

  /**
   * Merges a column into the data array, carrying the last known value
   * forward over quarter hours the series hasn't reached yet.
   *
   * SMARD occasionally leaves a single series unpublished for hours — a
   * stall on one transmission system operator's side, not the usual
   * few-minute gap between files — and without this, requiring every column
   * at once in complete() would drop every quarter hour until that one
   * series caught up, freezing the whole site over a single stalled reading
   * rather than just that one.
   *
   * @param array                $data   The data array to merge into
   * @param string               $column The column
   * @param array<string,float>  $values The column's values, keyed by time
   * @param array<string>        $times  The times to fill, in order
   */
  private static function carryForward(
    array  &$data,
    string $column,
    array  $values,
    array  $times
  ): void {
    $last = null;

    foreach ($times as $time) {
      if (isset($values[$time])) {
        $last = $values[$time];
      }

      if ($last !== null) {
        $data[$time][$column] = $last;
      }
    }
  }

  /**
   * Filters out times that not every column reaches.
   *
   * This is the fallback for a column that has no value at all within the
   * period read — most often the very first quarter hours of a new
   * database, before carryForward() has anything to carry.
   *
   * @param array         $data    The data
   * @param array<string> $columns The columns each time must cover
   *
   * @return array<string,array<string,float>>
   */
  private static function complete(array $data, array $columns): array {
    $complete = array_filter(
      $data,
      fn ($values) => count($values) === count($columns)
    );

    ksort($complete);

    return $complete;
  }

  /**
   * Builds insertable rows.
   *
   * @param array         $data    The data
   * @param array<string> $columns The columns to include
   */
  private static function rows(array $data, array $columns): array {
    return array_map(
      fn ($time) => array_merge(
        [$time],
        array_map(fn ($column) => $data[$time][$column], $columns)
      ),
      array_keys($data)
    );
  }
}
