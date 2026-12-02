<?php

namespace App\Os;

/**
 * In welke omgeving een verzoek werkt: het echte systeem of de demo.
 *
 * De demo heeft eigen tabellen (os_demo_rows, os_demo_meta, os_demo_changes,
 * os_demo_agent_runs). Alles wat de staat leest of schrijft, vraagt de
 * tabelnaam hier op, dus er is geen plek waar een vergeten voorwaarde demo
 * en echt door elkaar kan halen. De middleware DemoSpace zet de omgeving per
 * verzoek aan de hand van het account (users.demo) en zet hem daarna terug;
 * opdrachten op de server (artisan, de agents op het rooster, aanvragen van
 * de website) werken altijd op het echte systeem, tenzij ze run() gebruiken.
 */
final class Space
{
    private static bool $demo = false;

    public static function isDemo(): bool
    {
        return self::$demo;
    }

    /** 'os_rows' wordt in de demo 'os_demo_rows'. */
    public static function table(string $name): string
    {
        return self::$demo ? 'os_demo_'.substr($name, 3) : $name;
    }

    /** Sleutels in de cache (de beurt voor de automations, het slot bij installeren) per omgeving. */
    public static function key(string $key): string
    {
        return self::$demo ? 'demo:'.$key : $key;
    }

    /**
     * Voer iets uit in de demo (true) of in het echte systeem (false); daarna
     * geldt weer wat ervoor gold.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function run(bool $demo, callable $work): mixed
    {
        $before = self::$demo;
        self::$demo = $demo;

        try {
            return $work();
        } finally {
            self::$demo = $before;
        }
    }
}
