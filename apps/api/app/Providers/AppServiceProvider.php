<?php

namespace App\Providers;

use App\Modules\Documents\Antivirus\AntivirusScanner;
use App\Modules\Documents\Antivirus\SimulatedScanner;
use App\Modules\Documents\Support\DocumentStore;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Antivirus de los documentos: el motor que diga config/documents.php.
        $this->app->bind(AntivirusScanner::class, fn () => match (config('documents.antivirus')) {
            'simulated' => new SimulatedScanner,
            'clamav' => new \App\Modules\Documents\Antivirus\ClamAvScanner(
                (string) config('documents.clamav_socket'),
                (int) config('documents.clamav_timeout'),
            ),
            default => throw new \RuntimeException('Antivirus de documentos desconocido: '.config('documents.antivirus')),
        });

        // SaaS contable: llamadas reales o el simulador (nunca en producción).
        $this->app->singleton(\App\Modules\Accounting\Sync\AccountingSaasGateway::class, fn () => config('services.accounting_saas.driver') === 'fake' && ! $this->app->environment('production')
            ? new \App\Modules\Accounting\Sync\FakeAccountingSaasGateway
            : new \App\Modules\Accounting\Sync\HttpAccountingSaasGateway);

        // SaaS de RRHH: llamadas reales o el simulador del contrato (nunca en producción).
        $this->app->singleton(\App\Modules\Personal\HrSaas\HrSaasGateway::class, fn () => config('services.hr_saas.driver') === 'fake' && ! $this->app->environment('production')
            ? new \App\Modules\Personal\HrSaas\FakeHrSaasGateway
            : new \App\Modules\Personal\HrSaas\HttpHrSaasGateway);

        // Padrón de RUC y DNI: el servicio contratado o el falso de las pruebas.
        $this->app->bind(\App\Modules\Core\PartyLookup\PartyLookupProvider::class, fn () => config('party_lookup.driver') === 'http'
            ? new \App\Modules\Core\PartyLookup\HttpPartyLookupProvider(
                (string) config('party_lookup.url_ruc'),
                (string) config('party_lookup.url_dni'),
                config('party_lookup.token'),
                (string) config('party_lookup.query_parameter'),
                (array) config('party_lookup.fields'),
                (int) config('party_lookup.timeout'),
            )
            : new \App\Modules\Core\PartyLookup\FakePartyLookupProvider);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Adjuntos en el disco del servidor: el enlace temporal apunta a la ruta firmada de la API,
        // con el nombre de descarga que pide quien lo genera (ResponseContentDisposition, como en S3).
        if (config('filesystems.disks.'.DocumentStore::DISK.'.driver') === 'local') {
            Storage::disk(DocumentStore::DISK)->buildTemporaryUrlsUsing(function (string $path, $expiration, array $options = []) {
                preg_match('/filename="([^"]*)"/', (string) ($options['ResponseContentDisposition'] ?? ''), $match);

                return URL::temporarySignedRoute('documents.file', $expiration, array_filter([
                    'path' => $path,
                    'name' => $match[1] ?? null,
                ]));
            });
        }

        // Todo correo del sistema es transaccional: se lo dice al mailing (ver config/mail.php).
        Event::listen(MessageSending::class, function (MessageSending $event) {
            if (config('mail.transactional_header') && ! $event->message->getHeaders()->has('IsTransactional')) {
                $event->message->getHeaders()->addTextHeader('IsTransactional', 'True');
            }
        });
    }
}
