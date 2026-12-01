<?php
declare(strict_types=1);
namespace Juggernaut\Module\Bamboo;

/**
 * The module's only clock (practice-stack docs/program/packages/SIMCLINIC-CLOCK.md).
 *
 * Outside SimClinic mode this is the PHP clock. In SimClinic mode (OPENEMR_SIMCLINIC_MODE=true, synthetic
 * deployments only) the whole app runs on simulated time:
 *   1. inside a request, the X-SimClinic-As-Of instant (the same header applySimClinicClock gives the database);
 *   2. outside a request (background services, sidecar loops, CLI), the run's clock file
 *      (OPENEMR_SIMCLINIC_CLOCK_FILE, field synthetic_now);
 *   3. otherwise the database clock, which the request seam may already have set.
 * Any failure in SimClinic mode throws rather than act on the wrong clock.
 *
 * Login and credential plumbing (sessions, tokens, MFA, signatures, rate limits, TTLs) and outside-service times
 * do not use this clock; those lines read the PHP clock directly and carry the marker "simclinic-clock: real".
 * Keep this file identical in every module; only the namespace differs.
 */
final class SimClinicNow
{
    private const AS_OF = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:?\d{2})$/D';

    public static function now(?\DateTimeZone $zone = null): \DateTimeImmutable
    {
        $zone ??= new \DateTimeZone(date_default_timezone_get());
        if (!self::enabled()) {
            return new \DateTimeImmutable('now', $zone); // simclinic-clock: real (mode off: the real clock is the clock)
        }
        return self::simulated()->setTimezone($zone);
    }

    /** Unix seconds on the same clock (replaces time()). */
    public static function timestamp(): int
    {
        return self::now()->getTimestamp();
    }

    /** date()/gmdate() on the same clock. */
    public static function format(string $format, bool $utc = false): string
    {
        return self::now($utc ? new \DateTimeZone('UTC') : null)->format($format);
    }

    /** A relative expression ("+2 days", "today", "first day of next month") resolved against this clock. */
    public static function at(string $modifier, ?\DateTimeZone $zone = null): \DateTimeImmutable
    {
        $at = self::now($zone)->modify($modifier);
        if ($at === false) {
            throw new \InvalidArgumentException('Invalid relative time');
        }
        return $at;
    }

    public static function enabled(): bool
    {
        return getenv('OPENEMR_SIMCLINIC_MODE') === 'true';
    }

    private static function simulated(): \DateTimeImmutable
    {
        $header = trim((string) ($_SERVER['HTTP_X_SIMCLINIC_AS_OF'] ?? ''));
        if ($header !== '') {
            if (strlen($header) > 40 || !preg_match(self::AS_OF, $header)) {
                throw new \RuntimeException('SimClinic request clock invalid');
            }
            return new \DateTimeImmutable($header);
        }
        $file = (string) getenv('OPENEMR_SIMCLINIC_CLOCK_FILE');
        if ($file !== '' && is_file($file)) {
            $state = json_decode((string) file_get_contents($file), true);
            $value = is_array($state) ? (string) ($state['synthetic_now'] ?? '') : '';
            if ($value === '' || strlen($value) > 40 || !preg_match(self::AS_OF, $value)) {
                throw new \RuntimeException('SimClinic clock file invalid');
            }
            return new \DateTimeImmutable($value);
        }
        if (!function_exists('sqlQuery')) {
            throw new \RuntimeException('SimClinic clock unavailable');
        }
        try {
            $row = \sqlQuery('SELECT UNIX_TIMESTAMP() AS ts');
        } catch (\Throwable $e) {
            throw new \RuntimeException('SimClinic database clock unavailable', 0, $e);
        }
        if (!is_array($row) || !isset($row['ts']) || !is_numeric($row['ts'])) {
            throw new \RuntimeException('SimClinic database clock unavailable');
        }
        return new \DateTimeImmutable('@' . (int) $row['ts']);
    }
}
