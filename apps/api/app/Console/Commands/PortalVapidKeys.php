<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

/** Genera el par de claves VAPID de los avisos al celular del portal (se copian al .env de ese entorno). */
class PortalVapidKeys extends Command
{
    protected $signature = 'portal:vapid-keys';

    protected $description = 'Genera las claves VAPID para los avisos al celular del portal (Web Push)';

    public function handle(): int
    {
        try {
            $keys = VAPID::createVapidKeys();
        } catch (\Throwable $e) {
            $this->error('OpenSSL no pudo crear las claves: '.$e->getMessage());
            $this->line('En Windows (XAMPP), ejecute con la variable OPENSSL_CONF apuntando a C:\xampp\php\extras\ssl\openssl.cnf.');

            return self::FAILURE;
        }
        $this->line('Copie estas líneas al .env de este entorno (no las comparta):');
        $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);
        $this->line('Cambiarlas después obliga a cada persona del portal a volver a activar los avisos.');

        return self::SUCCESS;
    }
}
