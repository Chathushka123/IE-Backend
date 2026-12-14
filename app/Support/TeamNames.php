<?php

namespace App\Support;

use App\Factory;
use App\Team;
use Exception;
use Illuminate\Support\Str;

/**
 * Team names are unique per factory only. Where nothing but text identifies a team (spreadsheets, chart
 * labels), a name that more than one team has is written "Name (FACTORYCODE)". Both directions live here so
 * what one writes the other can read.
 */
class TeamNames
{
  /** @return array<int,string> team id => unambiguous name, for every team the request can see */
  public static function labels(): array
  {
    $teams = Team::with('factory:id,code')->get(['id', 'name', 'factory_id']);
    $counts = $teams->countBy(function ($team) {
      return Str::lower($team->name);
    });

    return $teams->mapWithKeys(function ($team) use ($counts) {
      $shared = $counts[Str::lower($team->name)] > 1 && $team->factory;

      return [$team->id => $shared ? "{$team->name} ({$team->factory->code})" : $team->name];
    })->all();
  }

  /**
   * The team an import cell means, for a row belonging to `$factoryId`: that factory's team of the name,
   * else the one a "(FACTORYCODE)" suffix points at, else the only team of the name anywhere. Never a guess
   * between several — a team may legitimately sit in another factory than the employee (a base team).
   * Returns null for a blank cell.
   */
  public static function resolve($value, $factoryId, string $label): ?int
  {
    $value = trim((string) $value);
    if ($value === '') {
      return null;
    }

    $matches = self::named($value)->get(['id', 'factory_id']);
    $own = $matches->firstWhere('factory_id', (int) $factoryId);
    if ($own) {
      return $own->id;
    }

    if (preg_match('/^(.+?)\s*\(([^()]+)\)$/', $value, $parts)) {
      $factory = Factory::whereRaw('LOWER(code) = ?', [Str::lower(trim($parts[2]))])->first();
      $team = $factory ? self::named($parts[1])->where('factory_id', $factory->id)->first() : null;
      if ($team) {
        return $team->id;
      }
    }

    if ($matches->count() === 1) {
      return $matches->first()->id;
    }
    if ($matches->count() > 1) {
      throw new Exception("{$label} '{$value}' is used by more than one factory — write it as '{$value} (factory code)'");
    }
    throw new Exception("{$label} '{$value}' not found");
  }

  private static function named(string $name)
  {
    return Team::whereRaw('LOWER(name) = ?', [Str::lower(trim($name))]);
  }
}
