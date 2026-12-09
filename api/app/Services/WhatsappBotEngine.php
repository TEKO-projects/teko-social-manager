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
    public const MAX_FALLBACKS = 2;        // tras 2 "no entendí" seguidos, el siguiente pasa con una persona
    public const MENU_SIZE = 9;            // opciones del menú; la 10.ª fila de la lista es siempre "Hablar con un asesor"
    public const MENU_WORDS = ['menu', 'menu principal', 'opciones', 'ver opciones', 'inicio', 'volver', 'ayuda', 'hola'];

    /** Cierres de conversación: no se contestan (desde oct-2026 cada respuesta cuenta para el cobro de Meta). */
    public const ACKS = ['gracias', 'muchas gracias', 'mil gracias', 'ok', 'okay', 'oki', 'okey', 'vale', 'listo', 'perfecto', 'dale', 'bien',
        'genial', 'excelente', 'entendido', 'de acuerdo', 'bueno', 'super', 'chevere', 'ya', 'si gracias', 'ok gracias', 'thanks', 'thank you'];

    public const DEFAULTS = [
        'welcome_text' => "¡Hola! 👋 Gracias por escribirnos. ¿En qué te podemos ayudar? Elige una opción o escribe *asesor* para hablar con una persona.",
        'fallback_text' => 'No entendí tu mensaje 🙈. Elige una de estas opciones (o escribe su número):',
        'away_text' => 'Ahora mismo estamos fuera de horario. Te respondemos en cuanto volvamos; mientras tanto, el asistente puede ayudarte.',
        'handoff_text' => 'Te paso con una persona del equipo. Te escribiremos en breve. 🙌',
        'handoff_keywords' => ['asesor', 'agente', 'humano', 'persona'],
    ];

    /** Reglas listas para empezar según el negocio. Los [corchetes] son datos que el dueño debe completar. */
    public const TEMPLATES = [
        'tienda' => ['label' => 'Tienda / ventas', 'rules' => [
            ['name' => 'Precios', 'keywords' => ['precio', 'precios', 'costo', 'cuanto cuesta', 'cuanto vale', 'catalogo'], 'reply_text' => "¡Claro, {nombre}! Estos son nuestros precios:\n[producto] — RD$[precio]\n[producto] — RD$[precio]\n\n¿Cuál te interesa?", 'buttons' => ['Comprar', 'Envíos']],
            ['name' => 'Envíos', 'keywords' => ['envio', 'envios', 'delivery', 'entrega', 'domicilio'], 'reply_text' => "Hacemos envíos a [zonas]. Costo: RD$[monto]. Tiempo de entrega: [tiempo].", 'buttons' => ['Comprar']],
            ['name' => 'Formas de pago', 'keywords' => ['pago', 'pagar', 'transferencia', 'tarjeta', 'efectivo'], 'reply_text' => "Aceptamos: [transferencia / tarjeta / efectivo contra entrega].\nCuenta: [banco y número].", 'buttons' => []],
            ['name' => 'Comprar', 'keywords' => ['comprar', 'pedido', 'ordenar', 'quiero'], 'reply_text' => "¡Perfecto! Envíanos el producto, la cantidad y tu dirección, y una persona del equipo confirma tu pedido.", 'buttons' => ['Hablar con asesor']],
            ['name' => 'Ubicación', 'keywords' => ['ubicacion', 'direccion', 'donde estan', 'local'], 'reply_text' => "Estamos en [dirección]. Mapa: [enlace de Google Maps]", 'buttons' => []],
        ]],
        'restaurante' => ['label' => 'Restaurante / comida', 'rules' => [
            ['name' => 'Menú', 'keywords' => ['menu', 'carta', 'platos', 'comida', 'precio'], 'reply_text' => "Este es nuestro menú de hoy, {nombre} 😋\n[enlace o lista del menú]", 'buttons' => ['Pedir delivery', 'Reservar']],
            ['name' => 'Pedir delivery', 'keywords' => ['delivery', 'pedido', 'domicilio', 'llevar'], 'reply_text' => "Escríbenos tu pedido y tu dirección. Delivery a [zonas], costo RD$[monto], tiempo aprox. [minutos] min.", 'buttons' => ['Hablar con asesor']],
            ['name' => 'Reservar', 'keywords' => ['reserva', 'reservar', 'mesa'], 'reply_text' => "Para reservar dinos: fecha, hora y cuántas personas. Te confirmamos enseguida.", 'buttons' => ['Hablar con asesor']],
            ['name' => 'Horario', 'keywords' => ['horario', 'abren', 'cierran', 'hora'], 'reply_text' => "Abrimos [días] de [hora] a [hora].", 'buttons' => []],
            ['name' => 'Ubicación', 'keywords' => ['ubicacion', 'direccion', 'donde estan'], 'reply_text' => "Estamos en [dirección]. Mapa: [enlace de Google Maps]", 'buttons' => []],
        ]],
        'servicios' => ['label' => 'Servicios / citas', 'rules' => [
            ['name' => 'Servicios', 'keywords' => ['servicio', 'servicios', 'que hacen', 'ofrecen'], 'reply_text' => "Ofrecemos:\n• [servicio 1]\n• [servicio 2]\n• [servicio 3]", 'buttons' => ['Precios', 'Agendar cita']],
            ['name' => 'Precios', 'keywords' => ['precio', 'precios', 'costo', 'cuanto cuesta', 'tarifa'], 'reply_text' => "Nuestras tarifas:\n[servicio] — RD$[precio]\n[servicio] — RD$[precio]", 'buttons' => ['Agendar cita']],
            ['name' => 'Agendar cita', 'keywords' => ['cita', 'agendar', 'turno', 'disponibilidad'], 'reply_text' => "Con gusto, {nombre}. Dinos el servicio, el día y la hora que prefieres, y te confirmamos.", 'buttons' => ['Hablar con asesor']],
            ['name' => 'Cotización', 'keywords' => ['cotizacion', 'cotizar', 'presupuesto'], 'reply_text' => "Cuéntanos qué necesitas (con fotos si puedes) y te enviamos una cotización.", 'buttons' => ['Hablar con asesor']],
            ['name' => 'Ubicación', 'keywords' => ['ubicacion', 'direccion', 'donde estan'], 'reply_text' => "Estamos en [dirección]. Mapa: [enlace de Google Maps]", 'buttons' => []],
        ]],
    ];

    /**
     * @param array $bot      Configuración (WhatsappBot como array)
     * @param array $rules    Reglas activas, en orden
     * @param array $contact  Estado: welcomed_at, last_away_at, paused_until (ISO o null), fallbacks (int), name (para {nombre})
     * @param array $message  ['text' => string|null, 'reply_id' => string|null]
     * @return array{replies: array, state: array, matched: ?string}
     */
    public static function decide(array $bot, array $rules, array $contact, array $message, CarbonImmutable $now): array
    {
        $state = array_intersect_key($contact, array_flip(['welcomed_at', 'last_away_at', 'paused_until']));
        $state['fallbacks'] = (int) ($contact['fallbacks'] ?? 0);
        $at = fn (?string $iso) => $iso ? CarbonImmutable::parse($iso) : null;
        $text = trim((string) ($message['text'] ?? ''));
        $replyId = (string) ($message['reply_id'] ?? '');
        $name = $contact['name'] ?? null;

        // Una persona está atendiendo: el bot no interviene.
        if (($p = $at($state['paused_until'] ?? null)) && $p->greaterThan($now)) {
            return ['replies' => [], 'state' => $state, 'matched' => 'paused'];
        }

        $norm = self::normalize($text);
        $handoffWords = array_map([self::class, 'normalize'], ($bot['handoff_keywords'] ?? null) ?: self::DEFAULTS['handoff_keywords']);
        if ($replyId === 'handoff' || self::matchesAny($norm, $handoffWords)) {
            return self::handoff($bot, $state, $now, $name);
        }

        // El cliente puede escribir el número de la opción del menú ("2"); el número siguiente a la última es el asesor.
        $menuRules = array_slice($rules, 0, self::MENU_SIZE);
        if (preg_match('/^\d{1,2}$/', $norm) && (int) $norm === count($menuRules) + 1) {
            return self::handoff($bot, $state, $now, $name);
        }
        $rule = preg_match('/^\d{1,2}$/', $norm) ? ($menuRules[(int) $norm - 1] ?? null) : self::findRule($rules, $norm, $replyId);
        $wantsMenu = !$rule && ($replyId === 'menu' || in_array($norm, self::MENU_WORDS, true));
        $welcomed = $at($state['welcomed_at'] ?? null);
        $needsWelcome = !$welcomed || $welcomed->lessThan($now->subHours(self::WELCOME_AGAIN_HOURS));

        // "gracias", "ok", 👍, stickers o audios de alguien ya atendido: callar ahorra un mensaje cobrado.
        if (!$rule && !$needsWelcome && ($norm === '' || in_array($norm, self::ACKS, true))) {
            return ['replies' => [], 'state' => $state, 'matched' => 'ack'];
        }

        if ($wantsMenu && !$needsWelcome) {
            $reply = self::menu('¿En qué más te puedo ayudar, {nombre}? Elige una opción 👇', $rules);
            $matched = 'menu';
            $state['fallbacks'] = 0;
        } elseif ($rule) {
            $reply = self::ruleReply($rule);
            $matched = 'rule:' . $rule['id'];
            $state['fallbacks'] = 0;
        } elseif ($needsWelcome) {
            $reply = self::menu(($bot['welcome_text'] ?? null) ?: self::DEFAULTS['welcome_text'], $rules);
            $matched = 'welcome';
            $state['fallbacks'] = 0;
        } elseif (++$state['fallbacks'] > self::MAX_FALLBACKS) {
            // El bot no logra ayudar: mejor una persona que repetir el menú (y pagar por cada repetición).
            return self::handoff($bot, $state, $now, $name);
        } else {
            $reply = self::menu(($bot['fallback_text'] ?? null) ?: self::DEFAULTS['fallback_text'], $rules);
            $matched = 'fallback';
        }
        $state['welcomed_at'] = $needsWelcome ? $now->toIso8601String() : $state['welcomed_at'];

        // Fuera de horario: el aviso va dentro de la misma respuesta (1 mensaje en vez de 2), una vez cada pocas horas.
        $replies = [$reply];
        if (!self::isOpen($bot, $now) && (!($a = $at($state['last_away_at'] ?? null)) || $a->lessThan($now->subHours(self::AWAY_EVERY_HOURS)))) {
            $replies = self::prepend(($bot['away_text'] ?? null) ?: self::DEFAULTS['away_text'], $reply);
            $state['last_away_at'] = $now->toIso8601String();
        }

        return ['replies' => array_map(fn ($r) => self::personalize($r, $name), $replies), 'state' => $state, 'matched' => $matched];
    }

    private static function handoff(array $bot, array $state, CarbonImmutable $now, ?string $name): array
    {
        $state['paused_until'] = $now->addMinutes(max(1, (int) ($bot['handoff_minutes'] ?? 120)))->toIso8601String();
        $state['fallbacks'] = 0;
        $text = ($bot['handoff_text'] ?? null) ?: self::DEFAULTS['handoff_text'];
        if (!self::isOpen($bot, $now)) {
            $text .= "\n\n" . (($bot['away_text'] ?? null) ?: self::DEFAULTS['away_text']);
        }

        return ['replies' => [self::personalize(self::textMsg($text), $name)], 'state' => $state, 'matched' => 'handoff'];
    }

    /** Texto visible de una respuesta (cuerpo o pie de foto), para guardarlo en la bandeja. */
    public static function bodyOf(array $reply): string
    {
        return (string) ($reply['text']['body'] ?? $reply['interactive']['body']['text'] ?? $reply['image']['caption'] ?? $reply['document']['caption'] ?? '');
    }

    /** Aplica $fn al texto visible de la respuesta, respetando el límite de cada tipo de mensaje. */
    private static function mapBody(array $reply, callable $fn): array
    {
        if (isset($reply['text']['body'])) {
            $reply['text']['body'] = mb_substr($fn($reply['text']['body']), 0, 4096);
        } elseif (isset($reply['interactive']['body']['text'])) {
            $reply['interactive']['body']['text'] = mb_substr($fn($reply['interactive']['body']['text']), 0, $reply['interactive']['type'] === 'list' ? 4096 : 1024);
        } else {
            foreach (['image', 'document'] as $k) {
                if (isset($reply[$k])) {
                    $reply[$k]['caption'] = mb_substr($fn($reply[$k]['caption'] ?? ''), 0, 1024);
                }
            }
        }

        return $reply;
    }

    /** Antepone un aviso en el mismo mensaje; si no cabe sin recortar la respuesta, lo manda aparte. */
    private static function prepend(string $notice, array $reply): array
    {
        $body = self::bodyOf($reply);
        $limit = isset($reply['text']) || ($reply['interactive']['type'] ?? '') === 'list' ? 4096 : 1024;
        if (mb_strlen($notice) + 2 + mb_strlen($body) > $limit) {
            return [self::textMsg($notice), $reply];
        }

        return [self::mapBody($reply, fn ($b) => $b === '' ? $notice : "$notice\n\n$b")];
    }

    /** {nombre} → primer nombre del cliente; sin nombre se quita limpio ("¡Hola, {nombre}!" → "¡Hola!"). */
    private static function personalize(array $reply, ?string $name): array
    {
        $first = trim(explode(' ', trim((string) $name))[0] ?? '');

        return self::mapBody($reply, fn ($b) => $first !== '' ? str_replace('{nombre}', $first, $b) : preg_replace('/,?\s*\{nombre\}/u', '', $b));
    }

    /** Respuesta de una regla: texto, botones y, si tiene, imagen o PDF (como encabezado si hay botones). */
    private static function ruleReply(array $rule): array
    {
        $media = trim((string) ($rule['media_url'] ?? ''));
        $reply = self::withButtons($rule['reply_text'], $rule['buttons'] ?? [], withMenu: true);
        if ($media === '') {
            return $reply;
        }
        $kind = preg_match('/\.pdf($|\?)/i', $media) ? 'document' : 'image';
        $file = [$kind => ['link' => $media] + ($kind === 'document' ? ['filename' => basename((string) parse_url($media, PHP_URL_PATH)) ?: 'archivo.pdf'] : [])];
        if ($reply['type'] === 'interactive') {
            $reply['interactive']['header'] = ['type' => $kind] + $file;

            return $reply;
        }
        $file[$kind]['caption'] = mb_substr($rule['reply_text'], 0, 1024);

        return ['type' => $kind] + $file;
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

    /** Con $withMenu, si queda hueco se añade «Ver opciones»: el cliente nunca se queda sin un botón para seguir. */
    private static function withButtons(string $body, array $buttons, bool $withMenu = false): array
    {
        $buttons = array_slice(array_values(array_filter(array_map('trim', $buttons))), 0, 3);
        $rows = array_map(fn ($b, $i) => ['id' => "btn:$i", 'title' => mb_substr($b, 0, 20)], $buttons, array_keys($buttons));
        if ($withMenu && count($rows) < 3) {
            $rows[] = ['id' => 'menu', 'title' => 'Ver opciones'];
        }
        if (!$rows) {
            return self::textMsg($body);
        }

        return ['type' => 'interactive', 'interactive' => [
            'type' => 'button',
            'body' => ['text' => mb_substr($body, 0, 1024)],
            'action' => ['buttons' => array_map(fn ($r) => ['type' => 'reply', 'reply' => $r], $rows)],
        ]];
    }

    /**
     * Menú de opciones; siempre incluye «Hablar con un asesor», así el cliente nunca queda atascado en "no entendí".
     * Hasta 2 reglas: botones. Más: lista numerada (el cliente también puede escribir el número).
     */
    private static function menu(string $body, array $rules): array
    {
        $rules = array_slice($rules, 0, self::MENU_SIZE);
        if (count($rules) <= 2) {
            $buttons = array_map(fn ($r) => ['type' => 'reply', 'reply' => ['id' => 'rule:' . $r['id'], 'title' => mb_substr($r['name'], 0, 20)]], $rules);
            $buttons[] = ['type' => 'reply', 'reply' => ['id' => 'handoff', 'title' => 'Hablar con asesor']];

            return ['type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => mb_substr($body, 0, 1024)], 'action' => ['buttons' => $buttons]]];
        }
        $rows = array_map(fn ($r, $i) => ['id' => 'rule:' . $r['id'], 'title' => mb_substr(($i + 1) . '. ' . $r['name'], 0, 24)], $rules, array_keys($rules));
        $rows[] = ['id' => 'handoff', 'title' => (count($rules) + 1) . '. Hablar con asesor'];

        return ['type' => 'interactive', 'interactive' => [
            'type' => 'list',
            'body' => ['text' => mb_substr($body, 0, 4096)],
            'action' => ['button' => 'Ver opciones', 'sections' => [['title' => 'Opciones', 'rows' => $rows]]],
        ]];
    }
}
