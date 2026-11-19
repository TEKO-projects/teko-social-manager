<?php

namespace App\Services;

use Carbon\CarbonImmutable;

/** Lógica de calendario compartida por la web y el MCP: huecos de publicación, mejores horas y reintentos. */
class PostingPlanner
{
    public const MAX_RETRIES = 3;

    /** Minutos de espera antes de cada reintento automático (1.º, 2.º, 3.º). */
    public const BACKOFF_MINUTES = [5, 15, 45];

    /** Siguientes $n huecos: días permitidos × horas, sin fechas anteriores a $notBefore. */
    public static function slots(int $n, CarbonImmutable $start, array $times, array $days, CarbonImmutable $notBefore): array
    {
        sort($times);
        $out = [];
        for ($day = $start; count($out) < $n && $day->diffInDays($start, true) <= 366 * 2; $day = $day->addDay()) {
            if (!in_array($day->dayOfWeek, $days, true)) {
                continue;
            }
            foreach ($times as $t) {
                [$h, $m] = array_map('intval', explode(':', $t));
                $slot = $day->setTime($h, $m);
                if ($slot->greaterThanOrEqualTo($notBefore) && count($out) < $n) {
                    $out[] = $slot;
                }
            }
        }

        return $out;
    }

    /**
     * Las $n horas (HH:00, en $tz) con más seguidores en línea, separadas al menos 3 h.
     * Instagram entrega online_followers por hora en horario del Pacífico.
     * shortcut: se asume America/Los_Angeles según la documentación de Meta; si Meta cambia la zona, ajustar SOURCE_TZ.
     */
    public static function bestHours(array $online, string $tz, int $n = 2): array
    {
        $byHour = self::parseOnline($online);
        if (!$byHour) {
            return [];
        }
        arsort($byHour);

        $ref = CarbonImmutable::now('America/Los_Angeles')->startOfDay();
        $picked = [];
        foreach (array_keys($byHour) as $hour) {
            $local = (int) $ref->setTime((int) $hour, 0)->setTimezone($tz)->format('G');
            foreach ($picked as $p) {
                if (min(abs($p - $local), 24 - abs($p - $local)) < 3) {
                    continue 2;
                }
            }
            $picked[] = $local;
            if (count($picked) === $n) {
                break;
            }
        }
        sort($picked);

        return array_map(fn ($h) => sprintf('%02d:00', $h), $picked);
    }

    /** Admite los dos formatos de Meta: total_value.breakdowns o values[].value {hora: n}. */
    private static function parseOnline(array $online): array
    {
        $metric = $online['data'][0] ?? null;
        if (!$metric) {
            return [];
        }
        $results = $metric['total_value']['breakdowns'][0]['results'] ?? null;
        if ($results) {
            $out = [];
            foreach ($results as $r) {
                $out[(int) ($r['dimension_values'][0] ?? 0)] = (int) ($r['value'] ?? 0);
            }

            return array_filter($out);
        }
        $last = end($metric['values']);
        $value = is_array($last) ? ($last['value'] ?? null) : null;

        return is_array($value) ? array_filter(array_map('intval', $value)) : [];
    }

    /** Un fallo que puede arreglarse solo (red, límite de uso, Meta caído). Los de credenciales o datos no se reintentan. */
    public static function isTransient(string $message): bool
    {
        $permanent = '/credenciales|plataformas v[aá]lidas|access token|OAuthException|session has expired|\(#?190\)|\(#?100\)|invalid parameter|permission|not supported|aspect ratio|unsupported|carrusel|caption/i';

        return !preg_match($permanent, $message);
    }
}
