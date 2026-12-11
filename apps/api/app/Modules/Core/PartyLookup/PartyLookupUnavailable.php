<?php

namespace App\Modules\Core\PartyLookup;

use RuntimeException;

/**
 * El proveedor de consulta no respondió. Distinto de «el documento no existe», que es null:
 * aquí no sabemos si existe, así que la pantalla deja escribir los datos a mano.
 */
class PartyLookupUnavailable extends RuntimeException {}
