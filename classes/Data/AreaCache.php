<?php

namespace KateMorley\Grid\Data;

/**
 * Keeps what each of the four control areas last answered on disk.
 *
 * An operator that has stopped reporting is estimated from its last report and
 * the day before it, which used to be read again on every update: from
 * 27 December 2026, with TenneT silent for days, that was the whole of the gap
 * from all four operators every five minutes, from a platform taking twenty
 * seconds a request. And one request of the four failing threw away the other
 * three, because nothing was left to estimate the fourth from; that stopped
 * around a hundred updates in three days. With the last answers kept, only the
 * past day needs reading, and an operator whose request fails is estimated as
 * one that has not reported.
 *
 * It is a convenience rather than a record: without the file the updates read
 * further back, as they did before.
 */
class AreaCache {
  private const FILE = '/var/lib/netz-live/areas.json';

  /**
   * Returns the stored answers, an array with a "generation" and a "forecasts"
   * key, each mapping an operator to an entry as merge() returns them.
   *
   * @return array{generation:array<string,array>,forecasts:array<string,array>}
   */
  public static function load(): array {
    $body = @file_get_contents(self::FILE);
    $data = $body === false ? null : json_decode($body, true);

    return [
      'generation' => is_array($data['generation'] ?? null) ? $data['generation'] : [],
      'forecasts'  => is_array($data['forecasts'] ?? null) ? $data['forecasts'] : []
    ];
  }

  /**
   * Stores one kind of answer, leaving the other as it is.
   *
   * Written beside the file and moved over it, so that an update cut short
   * leaves the last whole one. Failing to write is not worth stopping for.
   *
   * @param string              $key     The kind: "generation" or "forecasts"
   * @param array<string,array> $entries The entries, by operator
   */
  public static function store(string $key, array $entries): void {
    $body = json_encode([$key => $entries] + self::load());

    if ($body !== false && @file_put_contents(self::FILE . '.new', $body) === strlen($body)) {
      @rename(self::FILE . '.new', self::FILE);
    }
  }

  /**
   * Returns an entry holding a fresh answer and, before the period it covers,
   * what was stored: the Unix timestamps it reaches from and to, and the
   * series, by kind, type and time.
   *
   * Everything within the period comes from the fresh answer alone, so that a
   * figure an operator has withdrawn goes. A stored entry that does not adjoin
   * the period is dropped rather than leaving a hole in the middle.
   *
   * @param ?array $stored The stored entry, or null
   * @param array  $series The fresh series, by kind, type and time
   * @param int    $from   The start of the period read
   * @param int    $to     The end of the period read
   */
  public static function merge(?array $stored, array $series, int $from, int $to): array {
    if ($stored === null || $stored['from'] >= $from || $stored['to'] < $from) {
      return ['from' => $from, 'to' => $to, 'series' => $series];
    }

    $start = gmdate('"Y-m-d H:i:s"', $from);

    foreach ($stored['series'] as $kind => $types) {
      foreach ($types as $type => $values) {
        $series[$kind][$type] = ($series[$kind][$type] ?? []) + array_filter(
          $values,
          fn ($time) => $time < $start,
          ARRAY_FILTER_USE_KEY
        );

        ksort($series[$kind][$type]);
      }
    }

    return ['from' => $stored['from'], 'to' => max($to, $stored['to']), 'series' => $series];
  }

  /**
   * Returns an entry without anything before a time.
   *
   * @param array $entry The entry
   * @param int   $from  The Unix timestamp to keep from
   */
  public static function trim(array $entry, int $from): array {
    if ($entry['from'] >= $from) {
      return $entry;
    }

    $start = gmdate('"Y-m-d H:i:s"', $from);

    foreach ($entry['series'] as $kind => $types) {
      foreach ($types as $type => $values) {
        $entry['series'][$kind][$type] = array_filter(
          $values,
          fn ($time) => $time >= $start,
          ARRAY_FILTER_USE_KEY
        );
      }
    }

    $entry['from'] = $from;

    return $entry;
  }
}
