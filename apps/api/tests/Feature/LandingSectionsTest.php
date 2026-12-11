<?php

namespace Tests\Feature;

use App\Modules\Subscription\Support\PlatformSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/**
 * Landing → Secciones: secciones por modelo con borrador y publicado, saneadas campo por campo;
 * textos fijos editables en castellano e inglés; vista previa solo para el superadmin.
 */
class LandingSectionsTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;
    use PlatformSession;

    protected $connectionsToTransact = [null, 'pgsql_platform'];

    private function png(): UploadedFile
    {
        $img = imagecreatetruecolor(400, 300);
        $path = tempnam(sys_get_temp_dir(), 'landing').'.png';
        imagepng($img, $path);

        return new UploadedFile($path, 'foto.png', 'image/png', null, true);
    }

    private function create(string $type, string $name = 'Sección de prueba'): array
    {
        return $this->postJson('/api/v1/superadmin/landing/sections', ['type' => $type, 'name' => $name])->assertCreated()->json();
    }

    private function save(array $section, array $draft, ?string $name = null): \Illuminate\Testing\TestResponse
    {
        return $this->putJson("/api/v1/superadmin/landing/sections/{$section['id']}", ['name' => $name ?? $section['name'], 'draft' => $draft, 'lock_version' => $section['lock_version']]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        DB::connection('pgsql_platform')->table('landing_sections')->delete();
        PlatformSettings::set('landing_blocks', ['order' => ['cifras', 'faq', 'cta'], 'hidden' => []]);
        PlatformSettings::set('landing_texts', []);
        PlatformSettings::set('landing_texts_draft', []);
    }

    public function test_only_superadmins_edit_and_the_public_sees_only_published_content(): void
    {
        $this->postJson('/api/v1/superadmin/landing/sections', ['type' => 'cta', 'name' => 'x'])->assertUnauthorized();
        $this->getJson('/api/v1/superadmin/landing/preview')->assertUnauthorized();
        $this->makeTenant(['CRM']);
        $tenant = $this->makeUser('Administrador', ['tenant.manage']);
        $this->signIn($tenant);
        $this->postJson('/api/v1/superadmin/landing/sections', ['type' => 'cta', 'name' => 'x'])->assertForbidden();

        $this->signIn($this->superAdmin());
        $this->postJson('/api/v1/superadmin/landing/sections', ['type' => 'script', 'name' => 'x'])->assertStatus(422)->assertJsonValidationErrors('type');
        $s = $this->create('cta', 'Llamado de diciembre');
        $this->assertMatchesRegularExpression('/^s-[0-9a-f]{8}$/', $s['key']);
        $this->assertSame('DRAFT', $s['status']);
        $this->assertSame(['cifras', 'faq', $s['key'], 'cta'], PlatformSettings::get('landing_blocks')['order'], 'La sección nueva entra antes del llamado final.');

        // Publicar exige lo obligatorio en castellano y un botón con acción.
        $this->postJson("/api/v1/superadmin/landing/sections/{$s['id']}/publish")->assertStatus(422)->assertJsonValidationErrors(['title']);
        $s = $this->save($s, [
            'background' => 'navy', 'title' => ['es' => 'Pruebe 30 días', 'en' => ''], 'text' => ['es' => 'Sin tarjeta.', 'en' => 'No card.'],
            'button' => ['action' => 'demo', 'label' => ['es' => 'Agendar demo', 'en' => 'Book a demo']],
        ])->assertOk()->json();
        $this->assertTrue($s['missing_en'], 'Avisa que falta el inglés del título.');

        $this->app['auth']->forgetGuards();
        $this->assertSame([], $this->getJson('/api/v1/public/landing')->assertOk()->json('sections'), 'El borrador no se publica.');

        $this->signIn($this->superAdmin());
        $s = $this->postJson("/api/v1/superadmin/landing/sections/{$s['id']}/publish")->assertOk()->json();
        $this->assertSame('PUBLISHED', $s['status']);
        $s = $this->save($s, [...$s['draft'], 'title' => ['es' => 'Pruebe 60 días', 'en' => 'Try it for 60 days']])->assertOk()->json();
        $this->assertSame('CHANGED', $s['status']);

        // La vista previa muestra el borrador; la landing, lo publicado.
        $this->assertSame('Pruebe 60 días', $this->getJson('/api/v1/superadmin/landing/preview')->assertOk()->json('sections.0.content.title.es'));
        $this->app['auth']->forgetGuards();
        $public = $this->getJson('/api/v1/public/landing')->assertOk()->json();
        $this->assertSame('Pruebe 30 días', $public['sections'][0]['content']['title']['es']);
        $this->assertSame('navy', $public['sections'][0]['content']['background']);

        // Descartar vuelve a lo publicado; despublicar y luego borrar (quita la clave del orden).
        $this->signIn($this->superAdmin());
        $s = $this->postJson("/api/v1/superadmin/landing/sections/{$s['id']}/discard")->assertOk()->json();
        $this->assertSame('PUBLISHED', $s['status']);
        $this->deleteJson("/api/v1/superadmin/landing/sections/{$s['id']}")->assertStatus(422);
        $this->postJson("/api/v1/superadmin/landing/sections/{$s['id']}/unpublish")->assertOk()->assertJsonPath('status', 'DRAFT');
        $this->deleteJson("/api/v1/superadmin/landing/sections/{$s['id']}")->assertOk();
        $this->assertSame(['cifras', 'faq', 'cta'], PlatformSettings::get('landing_blocks')['order']);

        foreach (['create', 'update', 'publish', 'discard', 'unpublish', 'delete'] as $action) {
            $this->getJson("/api/v1/superadmin/audit?action=platform.landing_section.{$action}")->assertOk()->assertJsonPath('data.0.action', "platform.landing_section.{$action}");
        }

        // Las empresas no leen la tabla.
        $this->assertDatabaseRejects(fn () => DB::table('landing_sections')->count());
    }

    public function test_content_is_cleaned_field_by_field(): void
    {
        $this->signIn($this->superAdmin());
        $s = $this->create('text_image');
        $image = $this->post('/api/v1/superadmin/landing/images', ['image' => $this->png()], ['Accept' => 'application/json'])->assertCreated()->json();
        $this->assertTrue(Storage::disk('local')->exists('landing/'.$image['name']));

        $s = $this->save($s, [
            'background' => '#ff0000; position:fixed', 'side' => 'diagonal', 'image' => $image['name'], 'unknown' => '<script>alert(1)</script>',
            'title' => ['es' => "  <b>Hola</b>\x07 ", 'en' => 'Hi', 'fr' => 'Salut'],
            'body' => ['es' => "Uno\r\n\r\n\r\n\r\nDos", 'en' => ''],
            'button' => ['action' => 'link', 'url' => 'https://intelectaerp.com/precios', 'label' => ['es' => 'Ver', 'en' => 'See'], 'onclick' => 'x'],
        ])->assertOk()->json();
        $d = $s['draft'];
        $this->assertSame('white', $d['background'], 'Solo fondos de la lista.');
        $this->assertSame('left', $d['side']);
        $this->assertArrayNotHasKey('unknown', $d);
        $this->assertEquals(['es' => '<b>Hola</b>', 'en' => 'Hi'], $d['title'], 'Sin idiomas extra ni caracteres de control; el texto se muestra tal cual, nunca como HTML.');
        $this->assertSame("Uno\n\nDos", $d['body']['es']);
        $this->assertEqualsCanonicalizing(['action', 'label', 'url'], array_keys($d['button']));

        // Enlaces peligrosos, imágenes ajenas y textos largos se rechazan.
        foreach (['javascript:alert(1)', 'http://inseguro.test', '//otro.test/x', 'data:text/html,hola', 'https://x.test/"onmouseover=1'] as $bad) {
            $this->save($s, [...$d, 'button' => ['action' => 'link', 'url' => $bad, 'label' => ['es' => 'x', 'en' => '']]])->assertStatus(422)->assertJsonValidationErrors('button.url');
        }
        foreach (['/sitio', '#precios', 'mailto:ventas@intelectaerp.com'] as $ok) {
            $s = $this->save($s, [...$d, 'button' => ['action' => 'link', 'url' => $ok, 'label' => ['es' => 'x', 'en' => '']]])->assertOk()->json();
        }
        $this->save($s, [...$d, 'image' => '../../.env'])->assertStatus(422)->assertJsonValidationErrors('image');
        $this->save($s, [...$d, 'image' => '9b2f6a0e-1111-4c1c-9a1a-000000000000.webp'])->assertStatus(422);
        $this->save($s, [...$d, 'title' => ['es' => str_repeat('a', 161), 'en' => '']])->assertStatus(422)->assertJsonValidationErrors('title');

        // Dos personas: la que guarda con una versión vieja recibe 409.
        $this->save([...$s, 'lock_version' => $s['lock_version'] - 1], $d)->assertStatus(409);

        // Texto libre: mismo saneado del blog.
        $rich = $this->create('rich');
        $rich = $this->save($rich, ['html' => ['es' => '<p onclick="x()">Hola <a href="javascript:alert(1)">malo</a></p><script>alert(1)</script><iframe src="https://x.test"></iframe>', 'en' => '']])->assertOk()->json();
        $this->assertSame('<p>Hola <a>malo</a></p>', $rich['draft']['html']['es']);

        // Video: solo YouTube o Vimeo, guardado como identificador.
        $video = $this->create('video');
        $this->save($video, ['video' => 'https://evil.test/watch?v=dQw4w9WgXcQ'])->assertStatus(422)->assertJsonValidationErrors('video');
        $video = $this->save($video, ['video' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10'])->assertOk()->json();
        $this->assertEquals(['provider' => 'youtube', 'id' => 'dQw4w9WgXcQ'], $video['draft']['video']);
        $video = $this->save($video, ['video' => $video['draft']['video']])->assertOk()->json();
        $this->assertEquals(['provider' => 'youtube', 'id' => 'dQw4w9WgXcQ'], $video['draft']['video'], 'Lo guardado se conserva al volver a guardar.');
        $this->assertEquals(['provider' => 'vimeo', 'id' => '76979871'], $this->save($video, ['video' => 'https://vimeo.com/76979871'])->assertOk()->json('draft.video'));

        // Tarjetas: íconos de la lista y como máximo 6.
        $cards = $this->create('cards');
        $this->assertCount(2, $cards['draft']['items'], 'Un modelo nuevo trae los elementos mínimos.');
        $cards = $this->save($cards, ['items' => [['icon' => '<img src=x>', 'title' => ['es' => 'A', 'en' => '']], ['icon' => 'bolt', 'title' => ['es' => 'B', 'en' => '']]]])->assertOk()->json();
        $this->assertSame('bolt', $cards['draft']['items'][0]['icon']);
        $this->save($cards, ['items' => array_fill(0, 7, ['title' => ['es' => 'x', 'en' => '']])])->assertStatus(422)->assertJsonValidationErrors('items');
        $this->postJson("/api/v1/superadmin/landing/sections/{$cards['id']}/publish")->assertStatus(422)->assertJsonValidationErrors('title');

        // Testimonios y logos solo se publican con la autorización del cliente.
        $t = $this->create('testimonials');
        $t = $this->save($t, ['title' => ['es' => 'Clientes', 'en' => ''], 'items' => [['quote' => ['es' => 'Muy bueno', 'en' => ''], 'name' => ['es' => 'Ana', 'en' => '']]]])->assertOk()->json();
        $this->postJson("/api/v1/superadmin/landing/sections/{$t['id']}/publish")->assertStatus(422)->assertJsonValidationErrors('consent');
        $t = $this->save($t, [...$t['draft'], 'consent' => true])->assertOk()->json();
        $this->postJson("/api/v1/superadmin/landing/sections/{$t['id']}/publish")->assertOk();

        // Las imágenes salen como dirección pública y la marca de autorización no se publica.
        $s = $this->save($s, [...$d, 'button' => ['action' => 'none', 'label' => ['es' => '', 'en' => '']]])->assertOk()->json();
        $this->postJson("/api/v1/superadmin/landing/sections/{$s['id']}/publish")->assertOk();
        $this->app['auth']->forgetGuards();
        $public = collect($this->getJson('/api/v1/public/landing')->assertOk()->json('sections'))->keyBy('type');
        $this->assertSame('/api/v1/public/landing/images/'.$image['name'], $public['text_image']['content']['image']);
        $this->assertArrayNotHasKey('consent', $public['testimonials']['content']);
        $this->get('/api/v1/public/landing/images/'.$image['name'])->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->get('/api/v1/public/landing/images/..%2F.env')->assertNotFound();

        // Duplicar copia el borrador y la deja después de la original.
        $this->signIn($this->superAdmin());
        $copy = $this->postJson("/api/v1/superadmin/landing/sections/{$t['id']}/duplicate")->assertCreated()->json();
        $this->assertSame('DRAFT', $copy['status']);
        $this->assertSame('Muy bueno', $copy['draft']['items'][0]['quote']['es']);
        $order = PlatformSettings::get('landing_blocks')['order'];
        $this->assertSame(array_search($t['key'], $order, true) + 1, array_search($copy['key'], $order, true));
    }

    public function test_fixed_texts_have_a_draft_and_a_published_version(): void
    {
        $this->signIn($this->superAdmin());
        $this->putJson('/api/v1/superadmin/landing/texts', ['texts' => ['hero.title' => ['es' => 'Nuevo *título*', 'en' => 'New *title*'], 'hero.sub' => ['es' => '', 'en' => '']]])
            ->assertOk()->assertJsonPath('draft', ['hero.title' => ['es' => 'Nuevo *título*', 'en' => 'New *title*']]);
        $this->putJson('/api/v1/superadmin/landing/texts', ['texts' => ['<script>' => ['es' => 'x', 'en' => '']]])->assertStatus(422);
        $this->putJson('/api/v1/superadmin/landing/texts', ['texts' => ['hero.title' => ['es' => str_repeat('a', 601), 'en' => '']]])->assertStatus(422);

        $this->assertSame('Nuevo *título*', $this->getJson('/api/v1/superadmin/landing/preview')->json('texts')['hero.title']['es']);
        $this->app['auth']->forgetGuards();
        $this->assertSame([], $this->getJson('/api/v1/public/landing')->json('texts'));

        $this->signIn($this->superAdmin());
        $this->postJson('/api/v1/superadmin/landing/texts/publish')->assertOk();
        $this->putJson('/api/v1/superadmin/landing/texts', ['texts' => []])->assertOk();
        $this->assertSame('Nuevo *título*', $this->postJson('/api/v1/superadmin/landing/texts/discard')->assertOk()->json('draft')['hero.title']['es']);
        $this->app['auth']->forgetGuards();
        $this->assertSame('New *title*', $this->getJson('/api/v1/public/landing')->json('texts')['hero.title']['en']);
        $this->getJson('/api/v1/superadmin/audit?action=platform.landing_texts.publish')->assertOk()->assertJsonPath('data.0.action', 'platform.landing_texts.publish');
    }
}
