<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\Feature\Concerns\PlatformSession;
use Tests\TestCase;

/**
 * Blog de la landing y boletín: lo escriben los superadmins (HTML limpio, publicar o programar,
 * despublicar, imágenes), el público solo ve lo publicado, y el boletín guarda el consentimiento
 * y permite darse de baja. La app de las empresas no lee estas tablas.
 */
class BlogTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;
    use PlatformSession;

    protected $connectionsToTransact = [null, 'pgsql_platform'];

    private function png(): UploadedFile
    {
        $img = imagecreatetruecolor(2400, 1200);
        imagefill($img, 0, 0, imagecolorallocate($img, 27, 143, 201));
        $path = tempnam(sys_get_temp_dir(), 'blog').'.png';
        imagepng($img, $path);

        return new UploadedFile($path, 'portada.png', 'image/png', null, true);
    }

    public function test_superadmins_write_clean_articles_publish_schedule_and_unpublish(): void
    {
        Storage::fake('local');
        $this->signIn($this->superAdmin());

        $image = $this->post('/api/v1/superadmin/blog/images', ['image' => $this->png()], ['Accept' => 'application/json'])->assertCreated()->json();
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}\.webp$/', $image['name']);
        [$w] = getimagesizefromstring(Storage::disk('local')->get('blog/'.$image['name']));
        $this->assertSame(1600, $w, 'La imagen se reduce a 1600 px de ancho.');

        $body = '<h1>Título interno</h1><p style="color:red" onclick="alert(1)">Hola <strong>mundo</strong> <a href="javascript:alert(1)">malo</a> <a href="https://sunat.gob.pe">SUNAT</a></p>'
            .'<script>alert(1)</script><iframe src="https://x.test"></iframe><img src="https://otro.test/a.png"><img src="'.$image['url'].'" alt="Portada" onerror="x()">'
            .'<div><span>texto suelto</span></div>';
        $post = $this->postJson('/api/v1/superadmin/blog/posts', [
            'title' => 'Conciliación bancaria en 10 minutos', 'excerpt' => 'Cómo cruzar extractos.', 'tag' => 'Tesorería',
            'cover_image' => $image['name'], 'body_html' => $body, 'author_name' => 'Equipo IntelectaERP',
        ])->assertCreated()->json();

        $this->assertSame('conciliacion-bancaria-en-10-minutos', $post['slug']);
        $this->assertSame('DRAFT', $post['status']);
        $clean = $post['body_html'];
        $this->assertStringContainsString('<h2>Título interno</h2>', $clean);
        $this->assertStringContainsString('<strong>mundo</strong>', $clean);
        $this->assertStringContainsString('href="https://sunat.gob.pe" target="_blank" rel="noopener noreferrer nofollow"', $clean);
        $this->assertStringContainsString('texto suelto', $clean);
        foreach (['<script', 'onclick', 'onerror', 'style=', 'javascript:', '<iframe', 'otro.test', '<div', '<span'] as $bad) {
            $this->assertStringNotContainsString($bad, $clean, "Quedó «{$bad}» en el HTML.");
        }
        $this->assertStringContainsString('src="'.$image['url'].'"', $clean);

        // Un borrador no se ve en público.
        $this->getJson('/api/v1/public/blog/posts/'.$post['slug'])->assertNotFound();

        // Editar con una versión vieja no pisa lo que otro guardó.
        $this->putJson("/api/v1/superadmin/blog/posts/{$post['id']}", ['title' => 'Otro título', 'lock_version' => 99])->assertStatus(409);
        // Publicar sin resumen ni texto no se puede.
        $empty = $this->postJson('/api/v1/superadmin/blog/posts', ['title' => 'Vacío'])->assertCreated()->json();
        $this->postJson("/api/v1/superadmin/blog/posts/{$empty['id']}/publish")->assertStatus(422)->assertJsonValidationErrors(['excerpt', 'body_html']);

        // Programado para mañana: no se ve todavía.
        $this->postJson("/api/v1/superadmin/blog/posts/{$post['id']}/publish", ['published_at' => now()->addDay()->toIso8601String()])
            ->assertOk()->assertJsonPath('status', 'SCHEDULED');
        $this->getJson('/api/v1/public/blog')->assertOk()->assertJsonPath('total', 0);

        // Publicado ahora: aparece en la lista, con su etiqueta, y en su página.
        $this->postJson("/api/v1/superadmin/blog/posts/{$post['id']}/publish")->assertOk()->assertJsonPath('status', 'PUBLISHED');
        $list = $this->getJson('/api/v1/public/blog?limit=3')->assertOk()->json();
        $this->assertSame(1, $list['total']);
        $this->assertSame(['Tesorería'], $list['tags']);
        $this->assertArrayNotHasKey('id', $list['data'][0]);
        $page = $this->getJson('/api/v1/public/blog/posts/'.$post['slug'])->assertOk()->json();
        $this->assertSame($image['url'], $page['cover']);
        $this->assertSame([], $page['related']);

        // La imagen se sirve sola, con caché larga.
        $this->get($image['url'])->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/api/v1/public/blog/images/../../.env')->assertNotFound();

        // Un publicado no se borra: primero se despublica.
        $this->deleteJson("/api/v1/superadmin/blog/posts/{$post['id']}")->assertStatus(422);
        $this->postJson("/api/v1/superadmin/blog/posts/{$post['id']}/unpublish")->assertOk()->assertJsonPath('status', 'DRAFT');
        $this->getJson('/api/v1/public/blog/posts/'.$post['slug'])->assertNotFound();
        $this->deleteJson("/api/v1/superadmin/blog/posts/{$empty['id']}")->assertOk();

        $this->getJson('/api/v1/superadmin/audit?action=platform.blog.publish')->assertOk()->assertJsonPath('data.0.action', 'platform.blog.publish');
    }

    public function test_only_superadmins_manage_the_blog_and_the_app_cannot_read_its_tables(): void
    {
        $this->makeTenant(['CRM']);
        $this->signIn($this->makeUser('Administrador', ['tenant.manage']));
        $this->getJson('/api/v1/superadmin/blog/posts')->assertForbidden();
        $this->postJson('/api/v1/superadmin/blog/posts', ['title' => 'x'])->assertForbidden();

        $this->assertDatabaseRejects(fn () => DB::table('blog_posts')->count());
        $this->assertDatabaseRejects(fn () => DB::table('newsletter_subscribers')->count());
    }

    public function test_the_newsletter_keeps_the_consent_hides_who_is_subscribed_and_allows_leaving(): void
    {
        $this->postJson('/api/v1/public/blog/newsletter', ['email' => 'gerencia@empresa.pe'])->assertStatus(422)->assertJsonValidationErrors('consent');
        $this->postJson('/api/v1/public/blog/newsletter', ['email' => 'robot@spam.test', 'consent' => true, 'website' => 'http://spam'])->assertStatus(422);

        $first = $this->postJson('/api/v1/public/blog/newsletter', ['email' => 'Gerencia@Empresa.pe', 'consent' => true])->assertCreated()->json('message');
        $again = $this->postJson('/api/v1/public/blog/newsletter', ['email' => 'gerencia@empresa.pe', 'consent' => true])->assertCreated()->json('message');
        $this->assertSame($first, $again, 'La respuesta no revela si el correo ya estaba.');

        $row = DB::connection('pgsql_platform')->table('newsletter_subscribers')->where('email', 'gerencia@empresa.pe')->first();
        $this->assertNotNull($row);
        $this->assertStringContainsString('Puedo darme de baja', $row->consent_text);

        $this->postJson('/api/v1/public/blog/newsletter/unsubscribe', ['token' => $row->unsubscribe_token])->assertOk()->assertJsonPath('message', 'Te diste de baja del boletín.');
        $this->assertNotNull(DB::connection('pgsql_platform')->table('newsletter_subscribers')->where('id', $row->id)->value('unsubscribed_at'));

        // El superadmin ve la lista (con quién se dio de baja).
        $this->signIn($this->superAdmin());
        $subs = $this->getJson('/api/v1/superadmin/blog/subscribers')->assertOk()->json();
        $this->assertSame(0, $subs['active']);
        $this->assertSame('gerencia@empresa.pe', $subs['data'][0]['email']);
    }
}
