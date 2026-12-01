<?php

namespace App\Services\Analytics;

use Illuminate\Support\Facades\Http;
use MaxMind\Db\Reader;
use RuntimeException;
use Throwable;

/**
 * Country lookup from the free "IP to Country Lite" database by DB-IP (https://db-ip.com, CC BY 4.0),
 * stored on the server and refreshed monthly. Lookups happen locally: no visitor address is sent anywhere,
 * and only the two-letter country code is kept (as a daily total).
 */
class GeoIp
{
    private ?Reader $reader = null;

    private bool $opened = false;

    public static function path(): string
    {
        return storage_path('app/geoip/dbip-country-lite.mmdb');
    }

    /** Two-letter country code, or null when unknown (private address, no database, not found). */
    public function country(?string $ip): ?string
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }
        $reader = $this->reader();
        if ($reader === null) {
            return null;
        }
        try {
            $record = $reader->get($ip);
            $code = is_array($record) ? ($record['country']['iso_code'] ?? null) : null;

            return is_string($code) && preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** English country name for a code ("NG" -> "Nigeria"). */
    public static function name(string $code): string
    {
        if (! preg_match('/^[A-Z]{2}$/', $code)) {
            return $code;
        }
        $name = class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$code, 'en') : '';

        return $name !== '' && $name !== $code ? $name : $code;
    }

    /**
     * Download this month's database (or last month's, early in the month), check that it opens and
     * answers a known address, then replace the current file in one step. Returns the source URL.
     */
    public static function update(): string
    {
        $errors = [];
        foreach ([now('UTC'), now('UTC')->subMonthNoOverflow()] as $month) {
            $url = 'https://download.db-ip.com/free/dbip-country-lite-'.$month->format('Y-m').'.mmdb.gz';
            try {
                $response = Http::timeout(120)->withHeaders(['User-Agent' => 'NaijaMirror-GeoIP-Updater/1.0'])->get($url);
            } catch (Throwable $e) {
                $errors[] = $url.': '.$e->getMessage();

                continue;
            }
            if (! $response->successful()) {
                $errors[] = $url.': HTTP '.$response->status();

                continue;
            }
            $gz = $response->body();
            if (strlen($gz) < 100_000 || strlen($gz) > 50_000_000) {
                throw new RuntimeException('Unexpected download size from '.$url.' ('.strlen($gz).' bytes).');
            }
            $data = gzdecode($gz);
            if ($data === false || strlen($data) > 200_000_000) {
                throw new RuntimeException('The download from '.$url.' is not a valid gzip file.');
            }

            $dir = dirname(self::path());
            if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new RuntimeException('Cannot create '.$dir);
            }
            $tmp = $dir.'/download-'.bin2hex(random_bytes(4)).'.mmdb';
            file_put_contents($tmp, $data);
            try {
                $check = new Reader($tmp);
                $known = $check->get('8.8.8.8')['country']['iso_code'] ?? null;
                $check->close();
                if ($known !== 'US') {
                    throw new RuntimeException('The database did not answer a known address correctly.');
                }
            } catch (Throwable $e) {
                @unlink($tmp);
                throw new RuntimeException('The downloaded database failed its check: '.$e->getMessage());
            }
            if (! rename($tmp, self::path())) {
                @unlink($tmp);
                throw new RuntimeException('Cannot replace '.self::path());
            }

            return $url;
        }

        throw new RuntimeException('No country database could be downloaded: '.implode('; ', $errors));
    }

    private function reader(): ?Reader
    {
        if (! $this->opened) {
            $this->opened = true;
            try {
                $this->reader = is_file(self::path()) ? new Reader(self::path()) : null;
            } catch (Throwable $e) {
                report($e);
                $this->reader = null;
            }
        }

        return $this->reader;
    }
}
