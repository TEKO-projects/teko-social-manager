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
        $this->assertSame('Hola Ana, cuesta 10', $r['replies'][0]['text']['body']);
        $this->assertSame('Hola, cuesta 10', $this->ask(['welcomed_at' => '2026-12-09T14:00:00Z'], 'precio')['replies'][0]['text']['body']);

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
        $this->assertStringStartsWith(E::DEFAULTS['away_text'] . "\n\nHola", $r['replies'][0]['text']['body']);
    }

    public function test_rule_media_becomes_header_or_document(): void
    {
        $r = $this->ask(['welcomed_at' => '2026-12-09T14:00:00Z'], 'menu');
        $this->assertSame('document', $r['replies'][0]['interactive']['header']['type']);
        $this->assertSame('menu.pdf', $r['replies'][0]['interactive']['header']['document']['filename']);

        $this->rules[1]['buttons'] = [];
        $this->rules[1]['media_url'] = 'https://x.com/foto.jpg';
        $r = $this->ask(['welcomed_at' => '2026-12-09T14:00:00Z'], 'menu');
        $this->assertSame(['link' => 'https://x.com/foto.jpg', 'caption' => 'Mira'], $r['replies'][0]['image']);
    }
}
