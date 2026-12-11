<?php

return [
    /*
    | Motor antivirus que analiza cada archivo antes de guardarlo (ver Documents\Antivirus).
    |
    |   simulated  No analiza de verdad: solo reconoce el archivo de prueba EICAR, el estándar con
    |              el que se comprueba que un antivirus responde. Cada archivo queda marcado como
    |              analizado por "SIMULATED", para saber cuáles hay que volver a revisar con uno real.
    |
    |   clamav     ClamAV real como servicio (`clamd`) en el mismo servidor, la opción A de
    |              docs/propuesta-antivirus.md. Hay que instalar `clamav-daemon` y `clamav-freshclam`
    |              y comprobar que el socket de abajo es el del servidor. Los archivos ya analizados
    |              con "SIMULATED" se vuelven a revisar con `php artisan documents:rescan`.
    */
    'antivirus' => env('DOCUMENTS_ANTIVIRUS', 'simulated'),

    /*
    | Socket de clamd, solo para el motor `clamav`. En Debian y Ubuntu el paquete deja
    | /var/run/clamav/clamd.ctl. También acepta tcp://127.0.0.1:3310 si clamd escucha por red.
    */
    'clamav_socket' => env('CLAMAV_SOCKET', '/var/run/clamav/clamd.ctl'),

    /*
    | Segundos que se espera a clamd. Si se agota, el archivo queda sin analizar y se rechaza.
    */
    'clamav_timeout' => (int) env('CLAMAV_TIMEOUT', 30),
];
