<?php
return [
    // ===== Email (SMTP) =====
    'mail' => [
        'enabled' => true,
        'host'    => 'smtp.gmail.com', // o tu SMTP
        'port'    => 587,
        'secure'  => 'tls', // 'ssl' o 'tls'
        'user'    => 'tu-correo@gmail.com',
        'pass'    => 'tu-password-o-app-password',
        'from'    => ['email' => 'soporte@tudominio.com', 'name' => 'Mesa de Ayuda'],
        'reply_to'=> ['email' => 'no-reply@tudominio.com', 'name' => 'No responder']
    ],

    // ===== WhatsApp (elige una) =====
    // --- Twilio ---
    'twilio' => [
        'enabled'        => false, // pon true si usarás Twilio
        'sid'            => 'ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
        'token'          => 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',
        'from_whatsapp'  => 'whatsapp:+14155238886' // número sandbox o verificado
    ],

    // --- WhatsApp Cloud API (Meta) ---
    'whatsapp_meta' => [
        'enabled'         => true, // pon true si usarás Meta
        'token'           => 'EAAB...TU_TOKEN_LARGO...',
        'phone_number_id' => '123456789012345', // ID del número de la app
        'waba_version'    => 'v20.0' // o la versión actual que te muestre Meta
    ],
];
