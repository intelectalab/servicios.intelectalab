<?php

namespace App\Modules\Finance\Gateways;

/**
 * Pasarela de pago del portal. Cada proveedor (Izipay, Mercado Pago, PayPal) es una clase que
 * cumple este contrato; ni el portal ni la confirmación del cobro saben cuál está conectada.
 *
 * El ERP nunca decide si un pago entró: eso lo dice el proveedor, y solo por `verify` (su aviso
 * firmado) o `fetch` (preguntándole). Lo que vuelve del navegador del cliente no se cree.
 */
interface PaymentGateway
{
    /** Nombre visible ("Izipay", "Mercado Pago", "PayPal"). */
    public function name(): string;

    /**
     * Abre el pago en la pasarela y devuelve lo que el navegador necesita para continuar.
     *
     * @param  object  $connection  fila de `payment_gateway_connections`
     * @param  object  $intent  fila de `payment_intents`
     * @param  array{name: ?string, email: ?string, document: ?string, return_url: string, cancel_url: string}  $context
     * @return array{kind: string, provider_reference: ?string, ...} kind = 'form' (se dibuja en el
     *         portal, con form_token y public_key) o 'redirect' (se manda al cliente a 'url')
     */
    public function start(object $connection, object $intent, array $context): array;

    /**
     * Comprueba que un aviso viene de verdad del proveedor y lo traduce. Devuelve null si la firma
     * no cuadra: entonces el aviso se descarta sin tocar nada.
     *
     * @param  array<string, string>  $headers  cabeceras en minúsculas
     * @return array{event_id: string, provider_reference: ?string, reference: ?string, outcome: ?PaymentOutcome}|null
     */
    public function verify(object $connection, string $body, array $headers, array $query): ?array;

    /**
     * Le pregunta al proveedor en qué quedó un pago. Es la fuente de verdad cuando su aviso solo
     * trae un identificador, y lo que usa la tarea que cierra los intentos que quedaron a medias.
     */
    public function fetch(object $connection, string $providerReference): PaymentOutcome;
}
