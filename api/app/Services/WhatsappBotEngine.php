<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Decide qué responde el bot a un mensaje entrante. Es puro (no envía ni guarda nada):
 * recibe el estado del contacto y devuelve las respuestas y el estado nuevo.
 * Lo usan el webhook real y el simulador de la página del bot.
 */
class WhatsappBotEngine
{
    public const WELCOME_AGAIN_HOURS = 24; // volver a saludar tras un día sin escribir
    public const AWAY_EVERY_HOURS = 12;    // no repetir el aviso de fuera de horario en cada mensaje

    public const DEFAULTS = [
        'welcome_text' => "¡Hola! 👋 Gracias por escribirnos. ¿En qué te podemos ayudar? Elige una opción o escribe *asesor* para hablar con una persona.",
        'fallback_text' => 'No entendí tu mensaje. Elige una opción o escribe *asesor* para hablar con una persona.',
        'away_text' => 'Ahora mismo estamos fuera de horario. Te respondemos en cuanto volvamos; mientras tanto, el asistente puede ayudarte.',
        'handoff_text' => 'Te paso con una persona del equipo. Te escribiremos en breve. 🙌',
        'handoff_keywords' => ['asesor', 'agente', 'humano', 'persona'],
    ];

    /**
     * @param array $bot      Configuración (WhatsappBot como array)
     * @param array $rules    Reglas activas, en orden
     * @param array $contact  Estado: welcomed_at, last_away_at, paused_until (ISO o null)
     * @param array $message  ['text' => string|null, 'reply_id' => string|null]
     * @return array{replies: array, state: array, matched: ?string}
     */
    public static function decide(array $bot, array $rules, array $contact, array $message, CarbonImmutable $now): array
    {
        $state = array_intersect_key($contact, array_flip(['welcomed_at', 'last_away_at', 'paused_until']));
        $at = fn (?string $iso) => $iso ? CarbonImmutable::parse($iso) : null;
        $text = trim((string) ($message['text'] ?? ''));
        $replyId = (string) ($message['reply_id'] ?? '');
        $replies = [];

        // Una persona está atendiendo: el bot no interviene.
        if (($p = $at($state['paused_until'] ?? null)) && $p->greaterThan($now)) {
            return ['replies' => [], 'state' => $state, 'matched' => 'paused'];
        }

        $norm = self::normalize($text);
        $handoffWords = array_map([self::class, 'normalize'], ($bot['handoff_keywords'] ?? null) ?: self::DEFAULTS['handoff_keywords']);
        if ($replyId === 'handoff' || self::matchesAny($norm, $handoffWords)) {
            $state['paused_until'] = $now->addMinutes(max(1, (int) ($bot['handoff_minutes'] ?? 120)))->toIso8601String();
            $text = ($bot['handoff_text'] ?? null) ?: self::DEFAULTS['handoff_text'];
            if (!self::isOpen($bot, $now)) {
                $text .= "\n\n" . (($bot['away_text'] ?? null) ?: self::DEFAULTS['away_text']);
            }

            return ['replies' => [self::textMsg($text)], 'state' => $state, 'matched' => 'handoff'];
        }

        // Fuera de horario: se avisa una vez cada pocas horas y el bot sigue ayudando.
        if (!self::isOpen($bot, $now) && (!($a = $at($state['last_away_at'] ?? null)) || $a->lessThan($now->subHours(self::AWAY_EVERY_HOURS)))) {
            $replies[] = self::textMsg(($bot['away_text'] ?? null) ?: self::DEFAULTS['away_text']);
            $state['last_away_at'] = $now->toIso8601String();
        }

        $rule = self::findRule($rules, $norm, $replyId);
        $welcomed = $at($state['welcomed_at'] ?? null);
        $needsWelcome = !$welcomed || $welcomed->lessThan($now->subHours(self::WELCOME_AGAIN_HOURS));

        if ($rule) {
            $replies[] = self::withButtons($rule['reply_text'], $rule['buttons'] ?? []);
            $matched = 'rule:' . $rule['id'];
        } elseif ($needsWelcome) {
            $replies[] = self::menu(($bot['welcome_text'] ?? null) ?: self::DEFAULTS['welcome_text'], $rules);
            $matched = 'welcome';
        } else {
            $replies[] = self::menu(($bot['fallback_text'] ?? null) ?: self::DEFAULTS['fallback_text'], $rules);
            $matched = 'fallback';
        }
        $state['welcomed_at'] = $needsWelcome ? $now->toIso8601String() : $state['welcomed_at'];

        return ['replies' => $replies, 'state' => $state, 'matched' => $matched];
    }

    /** Abierto si no hay horario configurado, o si ahora cae dentro de la franja del día. */
    public static function isOpen(array $bot, CarbonImmutable $now): bool
    {
        $hours = $bot['business_hours'] ?? null;
        if (!$hours) {
            return true;
        }
        $local = $now->setTimezone($bot['timezone'] ?? 'America/Santo_Domingo');
        $range = $hours[(string) $local->dayOfWeek] ?? null;
        if (!$range || count($range) !== 2) {
            return false;
        }
        $hm = $local->format('H:i');

        return $hm >= $range[0] && $hm < $range[1];
    }

    private static function findRule(array $rules, string $norm, string $replyId): ?array
    {
        foreach ($rules as $r) {
            if ($replyId === 'rule:' . $r['id']) {
                return $r;
            }
        }
        if ($norm === '') {
            return null;
        }
        foreach ($rules as $r) {
            // El nombre de la regla también sirve de palabra clave: así funcionan los botones de texto libre.
            $words = array_map([self::class, 'normalize'], array_merge($r['keywords'] ?? [], [$r['name']]));
            if (self::matchesAny($norm, $words)) {
                return $r;
            }
        }

        return null;
    }

    private static function matchesAny(string $norm, array $words): bool
    {
        foreach (array_filter($words) as $w) {
            if (preg_match('/(^|\s)' . preg_quote($w, '/') . '($|\s)/u', $norm)) {
                return true;
            }
        }

        return false;
    }

    /** minúsculas, sin acentos ni signos: "¿Cuánto CUESTA?" → "cuanto cuesta" */
    public static function normalize(string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9\s]/', ' ', Str::lower(Str::ascii($s)))));
    }

    private static function textMsg(string $body): array
    {
        return ['type' => 'text', 'text' => ['body' => mb_substr($body, 0, 4096)]];
    }

    private static function withButtons(string $body, array $buttons): array
    {
        $buttons = array_values(array_filter(array_map('trim', $buttons)));
        if (!$buttons) {
            return self::textMsg($body);
        }

        return ['type' => 'interactive', 'interactive' => [
            'type' => 'button',
            'body' => ['text' => mb_substr($body, 0, 1024)],
            'action' => ['buttons' => array_map(fn ($b, $i) => ['type' => 'reply', 'reply' => ['id' => "btn:$i", 'title' => mb_substr($b, 0, 20)]], array_slice($buttons, 0, 3), array_keys(array_slice($buttons, 0, 3)))],
        ]];
    }

    /** Menú con las reglas: botones si son 1-3, lista desplegable si son 4-10, solo texto si no hay. */
    private static function menu(string $body, array $rules): array
    {
        $rules = array_slice($rules, 0, 10);
        if (!$rules) {
            return self::textMsg($body);
        }
        if (count($rules) <= 3) {
            return ['type' => 'interactive', 'interactive' => [
                'type' => 'button',
                'body' => ['text' => mb_substr($body, 0, 1024)],
                'action' => ['buttons' => array_map(fn ($r) => ['type' => 'reply', 'reply' => ['id' => 'rule:' . $r['id'], 'title' => mb_substr($r['name'], 0, 20)]], $rules)],
            ]];
        }

        return ['type' => 'interactive', 'interactive' => [
            'type' => 'list',
            'body' => ['text' => mb_substr($body, 0, 4096)],
            'action' => [
                'button' => 'Ver opciones',
                'sections' => [['title' => 'Opciones', 'rows' => array_map(fn ($r) => ['id' => 'rule:' . $r['id'], 'title' => mb_substr($r['name'], 0, 24)], $rules)]],
            ],
        ]];
    }
}
