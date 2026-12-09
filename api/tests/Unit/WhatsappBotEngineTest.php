<?php

namespace Tests\Unit;

use App\Services\WhatsappBotEngine as E;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class WhatsappBotEngineTest extends TestCase
{
    private array $rules = [
        ['id' => 1, 'name' => 'Precios', 'keywords' => ['precio'], 'reply_text' => 'Hola {nombre}, cuesta 10', 'buttons' => [], 'media_url' => null],
        ['id' => 2, 'name' => 'Menú', 'keywords' => ['menu'], 'reply_text' => 'Mira', 'buttons' => ['Precios'], 'media_url' => 'https://x.com/menu.pdf'],
    ];

    private function ask(array $contact, string $text, array $bot = ['enabled' => true], ?CarbonImmutable $now = null): array
    {
        return E::decide($bot, $this->rules, $contact, ['text' => $text], $now ?? CarbonImmutable::parse('2026-12-09 15:00', 'UTC'));
    }

    public function test_variables_and_ack_and_fallback_limit(): void
    {
        $welcomed = ['welcomed_at' => '2026-12-09T14:00:00Z', 'name' => 'Ana Pérez'];

        $r = $this->ask($welcomed, '¿Precio?');
        $this->assertSame('Hola Ana, cuesta 10', $r['replies'][0]['interactive']['body']['text']);
        $this->assertSame('menu', $r['replies'][0]['interactive']['action']['buttons'][0]['reply']['id']); // siempre hay salida al menú
        $this->assertSame('Hola, cuesta 10', $this->ask(['welcomed_at' => '2026-12-09T14:00:00Z'], 'precio')['replies'][0]['interactive']['body']['text']);

        // Cierres y mensajes sin texto de alguien ya saludado: sin respuesta.
        $this->assertSame([], $this->ask($welcomed, '¡Muchas gracias!')['replies']);
        $this->assertSame([], $this->ask($welcomed, '👍')['replies']);
        // Pero un cliente nuevo que manda 👍 recibe la bienvenida.
        $this->assertSame('welcome', $this->ask([], '👍')['matched']);

        // 2 "no entendí" y el tercero pasa con una persona.
        $s = $welcomed;
        foreach (['fallback', 'fallback', 'handoff'] as $expected) {
            $r = $this->ask($s, 'blablabla');
            $this->assertSame($expected, $r['matched']);
            $s = $r['state'] + ['name' => 'Ana'];
        }
        $this->assertNotNull($r['state']['paused_until']);
    }

    public function test_away_notice_goes_inside_the_same_message(): void
    {
        $bot = ['enabled' => true, 'timezone' => 'UTC', 'business_hours' => ['3' => ['09:00', '10:00']]]; // cerrado a las 15:00 del miércoles
        $r = $this->ask(['welcomed_at' => '2026-12-09T14:00:00Z'], 'precio', $bot);

        $this->assertCount(1, $r['replies']);
        $this->assertStringStartsWith(E::DEFAULTS['away_text'] . "\n\nHola", $r['replies'][0]['interactive']['body']['text']);
    }

    public function test_rule_media_becomes_header_or_document(): void
    {
        $r = $this->ask(['welcomed_at' => '2026-12-09T14:00:00Z'], 'menu');
        $this->assertSame('document', $r['replies'][0]['interactive']['header']['type']);
        $this->assertSame('menu.pdf', $r['replies'][0]['interactive']['header']['document']['filename']);

        $this->rules[1]['buttons'] = [];
        $this->rules[1]['media_url'] = 'https://x.com/foto.jpg';
        $r = $this->ask(['welcomed_at' => '2026-12-09T14:00:00Z'], 'menu');
        $this->assertSame(['type' => 'image', 'image' => ['link' => 'https://x.com/foto.jpg']], $r['replies'][0]['interactive']['header']);
    }

    public function test_menu_always_offers_options_numbers_and_an_agent(): void
    {
        $welcomed = ['welcomed_at' => '2026-12-09T14:00:00Z'];

        // Sin reglas, el "no entendí" igual ofrece hablar con un asesor (antes era texto sin salida).
        $r = E::decide(['enabled' => true], [], $welcomed, ['text' => 'xyz'], CarbonImmutable::parse('2026-12-09 15:00', 'UTC'));
        $this->assertSame('handoff', $r['replies'][0]['interactive']['action']['buttons'][0]['reply']['id']);

        // Con 3+ reglas: lista numerada que termina en el asesor, y se puede elegir escribiendo el número.
        $this->rules[] = ['id' => 3, 'name' => 'Contacto', 'keywords' => [], 'reply_text' => 'Escríbenos', 'buttons' => [], 'media_url' => null];
        $rows = $this->ask($welcomed, 'xyz')['replies'][0]['interactive']['action']['sections'][0]['rows'];
        $this->assertSame(['1. Precios', '2. Menú', '3. Contacto', '4. Hablar con asesor'], array_column($rows, 'title'));
        $this->assertSame('rule:3', $this->ask($welcomed, '3')['matched']);
        $this->assertSame('handoff', $this->ask($welcomed, '4')['matched']);
        $this->assertSame('menu', $this->ask($welcomed, 'opciones')['matched']);
        $this->assertSame('menu', E::decide(['enabled' => true], $this->rules, $welcomed, ['text' => 'Ver opciones', 'reply_id' => 'menu'], CarbonImmutable::parse('2026-12-09 15:00', 'UTC'))['matched']);
    }
}
