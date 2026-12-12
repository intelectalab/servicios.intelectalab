<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\OperationsFixtures;
use Tests\TestCase;

/**
 * Configuración → Apariencia y Página de ingreso: colores, tipografía y modo con valores de la
 * lista; imágenes que se vuelven a dibujar; aviso que se apaga solo; permisos y aislamiento.
 */
class AppearanceTest extends TestCase
{
    use DatabaseTransactions;
    use OperationsFixtures;

    private function image(int $width, int $height, string $name = 'imagen.png'): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width, $height, imagecolorallocate($image, 200, 60, 40));
        ob_start();
        imagepng($image);

        return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
    }

    public function test_the_admin_saves_the_appearance_with_listed_values(): void
    {
        $this->makeTenant();
        $this->as($this->makeUser('Administración', ['tenant.manage']));

        // De fábrica.
        $this->getJson('/api/v1/branding')->assertOk()
            ->assertJsonPath('font', 'poppins')->assertJsonPath('default_theme', 'system')
            ->assertJsonPath('logo_dark', null)->assertJsonPath('favicon', null)->assertJsonPath('login_background', 'lines');

        $this->putJson('/api/v1/branding/appearance', ['primary_color' => '#0a7c3e', 'secondary_color' => '#d97706', 'font' => 'comic', 'default_theme' => 'dark'])
            ->assertStatus(422)->assertJsonValidationErrors('font');
        $this->putJson('/api/v1/branding/appearance', ['primary_color' => '#0a7c3e', 'font' => 'inter', 'default_theme' => 'negro'])
            ->assertStatus(422)->assertJsonValidationErrors('default_theme');
        $this->putJson('/api/v1/branding/appearance', ['primary_color' => 'verde', 'font' => 'inter', 'default_theme' => 'dark'])
            ->assertStatus(422)->assertJsonValidationErrors('primary_color');

        $this->putJson('/api/v1/branding/appearance', ['primary_color' => '#0a7c3e', 'secondary_color' => '#d97706', 'font' => 'inter', 'default_theme' => 'dark'])
            ->assertOk()
            ->assertJsonPath('primary_color', '#0A7C3E')->assertJsonPath('secondary_color', '#D97706')
            ->assertJsonPath('font', 'inter')->assertJsonPath('default_theme', 'dark')->assertJsonPath('customized', true);
        $this->assertSame(1, DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'branding.appearance')->count());

        // La pestaña Marca ya no manda colores: guardar el pie no los toca.
        $this->putJson('/api/v1/branding', ['address' => 'Av. Industrial 450', 'email' => null, 'phone' => null, 'website' => null])->assertOk()
            ->assertJsonPath('primary_color', '#0A7C3E')->assertJsonPath('secondary_color', '#D97706')->assertJsonPath('address', 'Av. Industrial 450');

        // Volver al diseño de fábrica es guardar sus valores.
        $this->putJson('/api/v1/branding/appearance', ['primary_color' => '#1B8FC9', 'secondary_color' => null, 'font' => 'poppins', 'default_theme' => 'system'])
            ->assertOk()->assertJsonPath('customized', false)->assertJsonPath('font', 'poppins');

        // La base tampoco acepta valores fuera de la lista.
        $this->assertDatabaseRejects(fn () => DB::table('company_branding')->where('tenant_id', $this->tenantId)->update(['font' => 'comic']));
    }

    public function test_images_are_redrawn_and_can_be_removed(): void
    {
        $this->makeTenant();
        $this->as($this->makeUser('Administración', ['tenant.manage']));

        // Lo que no es imagen no entra.
        $fake = UploadedFile::fake()->createWithContent('icono.png', '<?php echo 1; ?>');
        $this->post('/api/v1/branding/images/favicon', ['image' => $fake], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('image');
        $this->post('/api/v1/branding/images/otra-cosa', ['image' => $this->image(64, 64)], ['Accept' => 'application/json'])->assertNotFound();

        // Ícono: cuadrado de 64 × 64 aunque llegue rectangular.
        $data = $this->post('/api/v1/branding/images/favicon', ['image' => $this->image(300, 200)], ['Accept' => 'application/json'])->assertOk()->json();
        $png = base64_decode(substr($data['favicon'], strlen('data:image/png;base64,')));
        $this->assertSame([64, 64], array_slice(getimagesizefromstring($png), 0, 2));

        // Logo para fondo oscuro: PNG acotado, con su tamaño.
        $data = $this->post('/api/v1/branding/images/logo-dark', ['image' => $this->image(1600, 400)], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame([800, 200], [$data['logo_dark_width'], $data['logo_dark_height']]);
        $this->assertStringStartsWith('data:image/png;base64,', $data['logo_dark']);

        // Fondo del ingreso: JPEG reducido; al subirlo, el fondo pasa a ser la imagen.
        $data = $this->post('/api/v1/branding/images/login-background', ['image' => $this->image(2400, 1500)], ['Accept' => 'application/json'])->assertOk()->json();
        $jpeg = base64_decode(substr($data['login_bg_image'], strlen('data:image/jpeg;base64,')));
        $this->assertSame([1600, 1000], array_slice(getimagesizefromstring($jpeg), 0, 2));
        $this->assertSame(['image', true], [$data['login_background'], $data['login_has_image']]);
        // La lectura normal no carga esa imagen (pesa); Configuración la pide aparte.
        $this->getJson('/api/v1/branding')->assertJsonPath('login_bg_image', null)->assertJsonPath('login_has_image', true);
        $this->assertNotNull($this->getJson('/api/v1/branding?with_login_image=1')->json('login_bg_image'));

        // Quitar la imagen vuelve al fondo de siempre.
        $this->deleteJson('/api/v1/branding/images/login-background')->assertOk()
            ->assertJsonPath('login_background', 'lines')->assertJsonPath('login_has_image', false);
        $this->deleteJson('/api/v1/branding/images/favicon')->assertOk()->assertJsonPath('favicon', null);
        $this->assertSame(2, DB::table('audit_logs')->where('tenant_id', $this->tenantId)->where('action', 'branding.image_removed')->count());
        // Sin imagen, no se puede elegir «imagen» de fondo.
        $this->putJson('/api/v1/branding/login-page', ['login_slug' => 'fondo-'.Str::lower(Str::random(5)), 'login_background' => 'image'])
            ->assertStatus(422)->assertJsonValidationErrors('login_background');
    }

    public function test_the_login_panel_and_its_notice_reach_the_public_page(): void
    {
        Cache::flush();
        $this->makeTenant();
        $this->as($this->makeUser('Administración', ['tenant.manage']));
        $slug = 'apariencia-'.Str::lower(Str::random(5));

        $this->putJson('/api/v1/branding/login-page', ['login_slug' => $slug, 'login_background' => 'nubes'])
            ->assertStatus(422)->assertJsonValidationErrors('login_background');
        $this->putJson('/api/v1/branding/login-page', ['login_slug' => $slug, 'login_notice' => 'Mantenimiento', 'login_notice_until' => now()->subHour()->toIso8601String()])
            ->assertStatus(422)->assertJsonValidationErrors('login_notice_until');

        $this->putJson('/api/v1/branding/login-page', [
            'login_slug' => $slug, 'login_welcome' => 'Ingresa con tu usuario.',
            'login_title' => 'Servicios a tiempo,', 'login_highlight' => 'sin papeles.',
            'login_background' => 'dots', 'login_panel_side' => 'right',
            'login_notice' => 'Mantenimiento el sábado de 8:00 a 12:00', 'login_notice_until' => now()->addHours(2)->toIso8601String(),
        ])->assertOk()->assertJsonPath('login_background', 'dots')->assertJsonPath('login_panel_side', 'right');

        $public = $this->getJson("/api/v1/public/login-brand/{$slug}")->assertOk()->json();
        $this->assertSame(['Servicios a tiempo,', 'sin papeles.', 'dots', 'right', 'Mantenimiento el sábado de 8:00 a 12:00'],
            [$public['title'], $public['highlight'], $public['background'], $public['panel_side'], $public['notice']]);

        // Al llegar la hora, el aviso deja de mostrarse solo (aunque la marca siga en caché).
        $this->travel(3)->hours();
        $this->getJson("/api/v1/public/login-brand/{$slug}")->assertOk()->assertJsonPath('notice', null)->assertJsonPath('title', 'Servicios a tiempo,');

        // Guardar solo el enlace y la bienvenida (como antes) no borra el panel.
        $this->putJson('/api/v1/branding/login-page', ['login_slug' => $slug, 'login_welcome' => 'Hola'])->assertOk()
            ->assertJsonPath('login_title', 'Servicios a tiempo,')->assertJsonPath('login_background', 'dots');
    }

    public function test_only_the_admin_changes_it_and_each_company_sees_its_own(): void
    {
        $this->makeTenant();
        $first = $this->tenantId;
        $this->as($this->makeUser('Administración', ['tenant.manage']));
        $this->putJson('/api/v1/branding/appearance', ['primary_color' => '#AA0000', 'font' => 'nunito_sans', 'default_theme' => 'light'])->assertOk();
        $this->post('/api/v1/branding/images/favicon', ['image' => $this->image(64, 64)], ['Accept' => 'application/json'])->assertOk();

        $seller = $this->makeUser('Ventas', ['quotations.view']);
        $this->as($seller);
        $this->getJson('/api/v1/branding')->assertOk()->assertJsonPath('font', 'nunito_sans');
        $this->putJson('/api/v1/branding/appearance', ['primary_color' => '#000000', 'font' => 'inter', 'default_theme' => 'dark'])->assertForbidden();
        $this->post('/api/v1/branding/images/favicon', ['image' => $this->image(64, 64)], ['Accept' => 'application/json'])->assertForbidden();
        $this->deleteJson('/api/v1/branding/images/favicon')->assertForbidden();

        // Otra empresa: su apariencia de fábrica, sin el ícono ni la tipografía de la primera.
        $this->makeTenant();
        $this->as($this->makeUser('Otra empresa', ['tenant.manage']));
        $this->getJson('/api/v1/branding')->assertOk()
            ->assertJsonPath('font', 'poppins')->assertJsonPath('favicon', null)->assertJsonPath('primary_color', '#1B8FC9');
        $this->deleteJson('/api/v1/branding/images/favicon')->assertOk();

        DB::statement("SET app.tenant_id = '{$first}'");
        $this->assertNotNull(DB::table('company_branding')->value('favicon_sha256'));
        $this->assertSame('nunito_sans', DB::table('company_branding')->value('font'));
    }
}
