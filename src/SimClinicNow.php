<?php
declare(strict_types=1);
namespace Juggernaut\Module\Bamboo;

/**
 * The module's only clock (practice-stack docs/program/packages/CLOCK-AUTHORITY.md, SIMCLINIC-CLOCK.md).
 *
 * CLINIC time (business facts) is now()/clinicSql(). Outside SimClinic mode it is the PHP clock. In SimClinic mode
 * (OPENEMR_SIMCLINIC_MODE=true, synthetic deployments only) it is simulated time:
 *   1. inside a request, the X-SimClinic-As-Of instant (the same header applySimClinicClock gives the database);
 *   2. outside a request (background services, sidecar loops, CLI), the run's clock file
 *      (OPENEMR_SIMCLINIC_CLOCK_FILE, field synthetic_now; the older SIMCLINIC_CLOCK_FILE, which may hold a bare
 *      timestamp, is still read when the new name is unset);
 *   3. otherwise the database clock, which the request seam may already have set.
 * Any failure in SimClinic mode throws rather than act on the wrong clock.
 *
 * Wire & storage helpers:
 *   - clinicZone()      resolves OpenEMR's configured IANA timezone (gbl_time_zone), never raw container UTC.
 *   - toClinicSql()     requires an explicit offset (Z or ±HH:MM), converts via setTimezone(clinicZone()),
 *                       and formats clinic-local DATETIME (`Y-m-d H:i:s`) for MySQL storage.
 *   - formatClinicIso() formats a stored clinic-local DATETIME as DST-accurate ISO-8601 (`DATE_ATOM`) in clinicZone().
 *
 * WALL time (retries, backoff, leases, token/grant lifetimes, TTLs, rate windows, audit recorded_at, outside-service
 * times) is real()/realSql()/realUtcSql(): the real clock in every mode. Module SQL never reads the database clock (NOW(),
 * CURDATE(), UTC_TIMESTAMP()): bind clinicSql() or realUtcSql() as a parameter instead, so a database session clock
 * set for OpenEMR core cannot move a module's timers.
 *
 * Keep this file identical in every module; only the namespace differs (practice-stack
 * cli/data/clock-gate-presence.py compares every copy with cli/data/clock/SimClinicNow.php).
 */
final class SimClinicNow
{
    private static ?\DateTimeImmutable $pinnedReal = null;

    public const AS_OF = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:?\d{2})$/D';

    public static function clinicZone(): \DateTimeZone
    {
        $configured = trim((string) ($GLOBALS['gbl_time_zone'] ?? ''));
        // No autoload: OpenEMR's bootstrap has already loaded the bag wherever it is in use, and a module fixture
        // without OpenEMR must not be made to resolve a core class.
        if ($configured === '' && class_exists(\OpenEMR\Core\OEGlobalsBag::class, false)) {
            try {
                $configured = trim((string) \OpenEMR\Core\OEGlobalsBag::getInstance()->get('gbl_time_zone', ''));
            } catch (\Throwable $e) {
                $configured = '';
            }
        }
        if ($configured === '') {
            $configured = trim((string) getenv('OPENEMR_PRACTICE_TIMEZONE'));
        }
        if ($configured === '') {
            $phpTz = date_default_timezone_get();
            $configured = ($phpTz !== '' && strtoupper($phpTz) !== 'UTC') ? $phpTz : 'America/New_York';
        }
        return new \DateTimeZone($configured);
    }

    public static function hasRequestClock(): bool
    {
        return self::enabled() && trim((string) ($_SERVER['HTTP_X_SIMCLINIC_AS_OF'] ?? '')) !== '';
    }

    /** Parse an offset-aware ISO-8601 instant (refusing naive strings) and convert to clinic-local SQL DATETIME. */
    public static function toClinicSql(string $iso): string
    {
        $raw = trim($iso);
        if ($raw === '' || strlen($raw) > 40 || !preg_match(self::AS_OF, $raw)) {
            throw new \InvalidArgumentException('Timestamp must include an explicit timezone offset (Z or ±HH:MM)');
        }
        $dt = new \DateTimeImmutable($raw);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            throw new \InvalidArgumentException('Invalid ISO-8601 timestamp');
        }
        return $dt->setTimezone(self::clinicZone())->format('Y-m-d H:i:s');
    }

    /** Format a stored clinic-local MySQL DATETIME (or offset-aware ISO string) with its exact DST offset. */
    public static function formatClinicIso(string $mysqlDatetime): string
    {
        $raw = trim($mysqlDatetime);
        if ($raw === '') {
            return '';
        }
        $zone = self::clinicZone();
        if (preg_match(self::AS_OF, $raw)) {
            return (new \DateTimeImmutable($raw))->setTimezone($zone)->format(\DateTimeInterface::ATOM);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $raw)) {
            return (new \DateTimeImmutable($raw . ' 00:00:00', $zone))->format(\DateTimeInterface::ATOM);
        }
        return (new \DateTimeImmutable($raw, $zone))->format(\DateTimeInterface::ATOM);
    }

    /** Format a stored clinic-local MySQL DATETIME (or offset-aware ISO string) as UTC `Z`, using the record's own DST offset. */
    public static function formatClinicUtc(string $mysqlDatetime): string
    {
        $raw = trim($mysqlDatetime);
        if ($raw === '') {
            return '';
        }
        $zone = self::clinicZone();
        $utc = new \DateTimeZone('UTC');
        if (preg_match(self::AS_OF, $raw)) {
            return (new \DateTimeImmutable($raw))->setTimezone($utc)->format('Y-m-d\TH:i:s\Z');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $raw)) {
            return (new \DateTimeImmutable($raw . ' 00:00:00', $zone))->setTimezone($utc)->format('Y-m-d\TH:i:s\Z');
        }
        return (new \DateTimeImmutable($raw, $zone))->setTimezone($utc)->format('Y-m-d\TH:i:s\Z');
    }

    public static function now(?\DateTimeZone $zone = null): \DateTimeImmutable
    {
        $zone ??= self::clinicZone();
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

    /** Clinic-local SQL DATETIME on the clinic clock, moved by $modifier when given: bind it where SQL had NOW(). */
    public static function clinicSql(?string $modifier = null): string
    {
        return ($modifier === null ? self::now() : self::at($modifier))->format('Y-m-d H:i:s');
    }

    /** WALL time: the real clock in every mode, also when SimClinic mode is on. */
    public static function real(?\DateTimeZone $zone = null): \DateTimeImmutable
    {
        $zone ??= new \DateTimeZone('UTC');
        if (self::$pinnedReal !== null) {
            return self::$pinnedReal->setTimezone($zone);
        }
        return new \DateTimeImmutable('now', $zone); // simclinic-clock: real (the wall clock)
    }

    /** Test seam only: fix the wall clock at an instant, or release it with null (as telesalud RealClock::pin). */
    public static function pinReal(?\DateTimeImmutable $at): void
    {
        self::$pinnedReal = $at;
    }

    /** Clinic-local SQL DATETIME on the wall clock, moved by $modifier when given: bind it where SQL had NOW() for a wall timer. */
    public static function realSql(?string $modifier = null): string
    {
        $at = self::real(self::clinicZone());
        if ($modifier !== null) {
            $at = $at->modify($modifier);
            if ($at === false) {
                throw new \InvalidArgumentException('Invalid relative time');
            }
        }
        return $at->format('Y-m-d H:i:s');
    }

    /** UTC SQL DATETIME on the wall clock, moved by $modifier when given: bind it where SQL had UTC_TIMESTAMP(). */
    public static function realUtcSql(?string $modifier = null): string
    {
        $at = self::real();
        if ($modifier !== null) {
            $at = $at->modify($modifier);
            if ($at === false) {
                throw new \InvalidArgumentException('Invalid relative time');
            }
        }
        return $at->format('Y-m-d H:i:s');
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
            $instant = new \DateTimeImmutable($header);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors && ($errors['warning_count'] || $errors['error_count'])) {
                throw new \RuntimeException('SimClinic request clock invalid');
            }
            return $instant;
        }
        $file = trim((string) getenv('OPENEMR_SIMCLINIC_CLOCK_FILE'));
        $legacy = $file === '';
        if ($legacy) {
            $file = trim((string) getenv('SIMCLINIC_CLOCK_FILE'));
        }
        // reset_clock removes clock.json between runs while the deployment path stays configured.
        if ($file !== '' && ($legacy || is_file($file))) {
            $raw = trim((string) @file_get_contents($file));
            $state = json_decode($raw, true);
            // The older variable may hold a bare timestamp instead of the run's clock.json.
            $value = is_array($state) ? ($state['synthetic_now'] ?? null) : ($legacy ? $raw : null);
            if (!is_string($value) || $value === '' || strlen($value) > 40 || !preg_match(self::AS_OF, $value)) {
                throw new \RuntimeException('SimClinic clock file invalid');
            }
            try {
                $instant = new \DateTimeImmutable($value);
            } catch (\Exception $e) {
                throw new \RuntimeException('SimClinic clock file invalid', 0, $e);
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors && ($errors['warning_count'] || $errors['error_count'])) {
                throw new \RuntimeException('SimClinic clock file invalid'); // a rolled-over date such as Feb 30
            }
            return $instant;
        }
        try {
            if (function_exists('sqlQuery')) {
                $row = \sqlQuery('SELECT UNIX_TIMESTAMP() AS ts');
            } elseif (class_exists(\OpenEMR\Common\Database\QueryUtils::class)) {
                $row = \OpenEMR\Common\Database\QueryUtils::querySingleRow('SELECT UNIX_TIMESTAMP() AS ts', []);
            } else {
                throw new \RuntimeException('SimClinic clock unavailable');
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('SimClinic database clock unavailable', 0, $e);
        }
        if (!is_array($row) || !isset($row['ts']) || !is_numeric($row['ts'])) {
            throw new \RuntimeException('SimClinic database clock unavailable');
        }
        return new \DateTimeImmutable('@' . (int) $row['ts']);
    }
}
