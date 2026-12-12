<?php

namespace Tests\Feature;

use App\Modules\Core\PartyLookup\FakePartyLookupProvider;
use App\Modules\Core\PartyLookup\HttpPartyLookupProvider;
use App\Modules\Core\PartyLookup\PartyLookupProvider;
use App\Modules\Core\PartyLookup\PartyLookupUnavailable;
use App\Services\Webhooks;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Consulta del padrón de RUC y DNI.
 *
 * Lo que importa de verdad: que «no existe» y «el servicio no responde» no se confundan. Si se
 * confunden, un RUC bueno queda sin dar de alta porque el proveedor estaba caído, o al revés,
 * alguien se queda esperando por un número mal escrito.
 */
class PartyLookupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        FakePartyLookupProvider::$unavailable = false;
        // Sin esto la comprobación de dirección segura resolvería un nombre que no existe.
        Webhooks::$resolver = fn () => ['200.48.225.130'];
    }

    protected function tearDown(): void
    {
        FakePartyLookupProvider::$unavailable = false;
        Webhooks::$resolver = null;
        parent::tearDown();
    }

    public function test_el_padron_falso_reconoce_un_ruc_conocido(): void
    {
        $identity = (new FakePartyLookupProvider)->lookup('RUC', '20100070970');

        $this->assertNotNull($identity);
        $this->assertSame('RUC', $identity->documentType);
        $this->assertStringContainsString('SUPERINTENDENCIA', $identity->name);
        $this->assertFalse($identity->hasTaxWarning());
    }

    public function test_un_ruc_de_baja_o_no_habido_se_marca_para_avisar(): void
    {
        $identity = (new FakePartyLookupProvider)->lookup('RUC', '20512333797');

        $this->assertNotNull($identity);
        $this->assertTrue($identity->hasTaxWarning(), 'Un RUC de baja tiene que avisar antes de facturarle.');
    }

    public function test_un_documento_desconocido_devuelve_null_y_no_una_excepcion(): void
    {
        $this->assertNull((new FakePartyLookupProvider)->lookup('RUC', '20999999999'));
    }

    public function test_el_servicio_caido_lanza_su_propia_excepcion(): void
    {
        FakePartyLookupProvider::$unavailable = true;

        $this->expectException(PartyLookupUnavailable::class);
        (new FakePartyLookupProvider)->lookup('RUC', '20100070970');
    }

    public function test_el_proveedor_http_trata_404_como_no_encontrado(): void
    {
        Http::fake(['*' => Http::response(['message' => 'no existe'], 404)]);

        $this->assertNull($this->httpProvider()->lookup('RUC', '20999999999'));
    }

    public function test_el_proveedor_http_trata_500_como_servicio_caido(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->expectException(PartyLookupUnavailable::class);
        $this->httpProvider()->lookup('RUC', '20100070970');
    }

    public function test_el_proveedor_http_acepta_varios_nombres_de_campo_y_el_envoltorio_data(): void
    {
        // Un proveedor que llama «nombre» a la razón social y envuelve todo en "data": el mapa de
        // campos tiene que encontrarlo igual, porque cada servicio peruano los nombra distinto.
        Http::fake(['*' => Http::response(['data' => [
            'nombre' => 'EMPRESA EJEMPLO S.A.C.',
            'direccion' => 'AV. EJEMPLO 123',
            'estado' => 'ACTIVO',
            'condicion' => 'HABIDO',
        ]], 200)]);

        $identity = $this->httpProvider()->lookup('RUC', '20123456789');

        $this->assertNotNull($identity);
        $this->assertSame('EMPRESA EJEMPLO S.A.C.', $identity->name);
        $this->assertSame('AV. EJEMPLO 123', $identity->address);
        $this->assertFalse($identity->hasTaxWarning());
    }

    public function test_un_dni_trae_los_dos_apellidos_por_separado(): void
    {
        // La ficha de persona guarda paterno y materno en cajas distintas: el materno no se pierde.
        Http::fake(['*' => Http::response([
            'nombreCompleto' => 'QUISPE MAMANI, ROSA ELENA',
            'nombres' => 'ROSA ELENA',
            'apellidoPaterno' => 'QUISPE',
            'apellidoMaterno' => 'MAMANI',
        ], 200)]);

        $identity = $this->httpProvider()->lookup('DNI', '87654321');

        $this->assertNotNull($identity);
        $this->assertSame('ROSA ELENA', $identity->givenNames);
        $this->assertSame('QUISPE', $identity->paternalSurname);
        $this->assertSame('MAMANI', $identity->maternalSurname);
        $this->assertSame('QUISPE MAMANI', $identity->familyName);
        $this->assertSame('MAMANI', $identity->toArray()['maternal_surname']);
    }

    public function test_un_dni_sin_partes_no_se_parte_a_ciegas(): void
    {
        Http::fake(['*' => Http::response(['nombreCompleto' => 'QUISPE MAMANI, ROSA ELENA'], 200)]);

        $identity = $this->httpProvider()->lookup('DNI', '87654321');

        $this->assertNotNull($identity);
        $this->assertNull($identity->givenNames);
        $this->assertNull($identity->paternalSurname);
        $this->assertNull($identity->familyName);
    }

    public function test_una_respuesta_sin_razon_social_es_no_encontrado(): void
    {
        // 200 con el cuerpo vacío: sin nombre no hay nada que rellenar, y tratarlo como
        // encontrado dejaría un cliente sin razón social.
        Http::fake(['*' => Http::response(['estado' => 'ACTIVO'], 200)]);

        $this->assertNull($this->httpProvider()->lookup('RUC', '20123456789'));
    }

    public function test_sin_direccion_configurada_avisa_en_lugar_de_salir_a_la_nada(): void
    {
        $provider = new HttpPartyLookupProvider('', '', null, 'numero', ['name' => 'razonSocial'], 8);

        $this->expectException(PartyLookupUnavailable::class);
        $provider->lookup('RUC', '20100070970');
    }

    public function test_una_direccion_que_no_es_https_se_rechaza(): void
    {
        // Las salidas del sistema pasan por Webhooks::safeTarget: http:// no se permite.
        $provider = new HttpPartyLookupProvider('http://interno.local/ruc', '', null, 'numero', ['name' => 'razonSocial'], 8);

        $this->expectException(PartyLookupUnavailable::class);
        $provider->lookup('RUC', '20100070970');
    }

    public function test_el_proveedor_que_se_usa_sale_de_la_configuracion(): void
    {
        config(['party_lookup.driver' => 'fake']);
        $this->assertInstanceOf(FakePartyLookupProvider::class, app(PartyLookupProvider::class));
    }

    private function httpProvider(): HttpPartyLookupProvider
    {
        return new HttpPartyLookupProvider(
            'https://padron.example.com/ruc',
            'https://padron.example.com/dni',
            'token-de-prueba',
            'numero',
            (array) config('party_lookup.fields'),
            8,
        );
    }
}
