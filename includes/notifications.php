<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

if (!function_exists('env')) {
    function env($arr, $key, $default=null) { return $arr[$key] ?? $default; }
}

require_once __DIR__ . '/../vendor/autoload.php'; // PHPMailer / Twilio si usas Composer

function loadNotifConfig(): array {
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/../config/notifications.php';
    }
    return $cfg;
}

/** =========================
 *  EMAIL
 *  ========================= */
function sendEmail(string $toEmail, string $toName, string $subject, string $html): bool {
    $cfg  = loadNotifConfig();
    $mailC= $cfg['mail'];
    if (!$mailC['enabled'] || !$toEmail) return false;

    $m = new PHPMailer(true);
    try {
        $m->isSMTP();
        $m->Host       = $mailC['host'];
        $m->Port       = (int)$mailC['port'];
        $m->SMTPSecure = $mailC['secure'];
        $m->SMTPAuth   = true;
        $m->Username   = $mailC['user'];
        $m->Password   = $mailC['pass'];

        $m->setFrom($mailC['from']['email'], $mailC['from']['name']);
        if (!empty($mailC['reply_to']['email'])) {
            $m->addReplyTo($mailC['reply_to']['email'], $mailC['reply_to']['name'] ?? '');
        }

        $m->addAddress($toEmail, $toName ?: $toEmail);
        $m->Subject = $subject;
        $m->isHTML(true);
        $m->Body    = $html;
        $m->AltBody = strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $html));

        return $m->send();
    } catch (MailException $e) {
        error_log("Email error: " . $e->getMessage());
        return false;
    }
}

/** =========================
 *  WHATSAPP - Twilio
 *  ========================= */
function sendWhatsAppTwilio(string $to, string $text): bool {
    $cfg = loadNotifConfig();
    $tw  = $cfg['twilio'];
    if (!$tw['enabled'] || !$to) return false;

    $sid   = $tw['sid'];
    $token = $tw['token'];
    $from  = $tw['from_whatsapp'];

    try {
        $client = new \Twilio\Rest\Client($sid, $token);
        $client->messages->create("whatsapp:".$to, [
            'from' => $from,
            'body' => $text
        ]);
        return true;
    } catch (Throwable $e) {
        error_log("Twilio WhatsApp error: ".$e->getMessage());
        return false;
    }
}

/** =========================
 *  WHATSAPP - Cloud API Meta
 *  ========================= */
function sendWhatsAppMeta(string $to, string $text): bool {
    $cfg  = loadNotifConfig();
    $wa   = $cfg['whatsapp_meta'];
    if (!$wa['enabled'] || !$to) return false;

    $url = "https://graph.facebook.com/{$wa['waba_version']}/{$wa['phone_number_id']}/messages";
    $payload = [
        'messaging_product' => 'whatsapp',
        'to' => $to,              // ej: +5025XXXXXXX
        'type' => 'text',
        'text' => ['body' => $text]
    ];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer '.$wa['token'],
            'Content-Type: application/json'
        ],
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20
    ]);
    $res = curl_exec($ch);
    $http= curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($res === false || $http >= 400) {
        error_log("Meta WA error (HTTP {$http}): ".($res ?: curl_error($ch)));
        curl_close($ch);
        return false;
    }
    curl_close($ch);
    return true;
}

/** =========================
 *  Facade: enviar notificación según preferencias del usuario
 *  ========================= */
function notifyUserMixed(
    mysqli $conn,
    int $userId,
    string $subject,
    string $messageText,
    ?string $messageHtml = null
): void {
    // Traer preferencias y contacto
    $stmt = $conn->prepare("SELECT username, email, phone_whatsapp, notif_email, notif_whatsapp FROM users WHERE id = ?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $u = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$u) return;

    $emailOk = false; $waOk = false;

    if ((int)$u['notif_email'] === 1 && !empty($u['email'])) {
        $emailOk = sendEmail((string)$u['email'], (string)$u['username'], $subject, $messageHtml ?? nl2br($messageText));
    }
    if ((int)$u['notif_whatsapp'] === 1 && !empty($u['phone_whatsapp'])) {
        // Prioriza Meta si está enabled; si no, Twilio
        $waOk = sendWhatsAppMeta((string)$u['phone_whatsapp'], $messageText)
             || sendWhatsAppTwilio((string)$u['phone_whatsapp'], $messageText);
    }

    // Registra en log (si tienes logEvent)
    if (function_exists('logEvent')) {
        $status = 'EMAIL='.($emailOk?'OK':'NO').';WA='.($waOk?'OK':'NO');
        logEvent((int)($_SESSION['user_id'] ?? 0), 'NOTIFICATION_SENT', "To user {$userId} | {$status} | {$subject}");
    }
}

/** Helpers de contenido predefinido (puedes extenderlos) */
function buildTicketCreatedMsg(array $ticket, string $authorName): array {
    $sbj = "Nuevo ticket #{$ticket['id']}: {$ticket['subject']}";
    $txt = "Hola, {$authorName}.\n\n".
           "Se ha creado tu ticket #{$ticket['id']}.\n".
           "Asunto: {$ticket['subject']}\n".
           "Prioridad: {$ticket['priority']}\n".
           "Estado: {$ticket['status']}\n\n".
           "Descripción:\n{$ticket['description']}\n\n".
           "— Mesa de Ayuda";
    $html= nl2br(htmlspecialchars($txt, ENT_QUOTES, 'UTF-8'));
    return [$sbj, $txt, $html];
}

function buildTicketUpdatedMsg(array $ticket, string $authorName, string $oldStatus, string $newStatus): array {
    $sbj = "Actualización ticket #{$ticket['id']}: {$ticket['subject']}";
    $txt = "Hola, {$authorName}.\n\n".
           "Tu ticket #{$ticket['id']} fue actualizado.\n".
           "Estado anterior: {$oldStatus}\n".
           "Estado nuevo: {$newStatus}\n".
           "Prioridad: {$ticket['priority']}\n".
           "Asignado a: ".($ticket['assigned_to'] ? ($ticket['assigned_name'] ?? 'Técnico') : 'Sin asignar')."\n\n".
           "— Mesa de Ayuda";
    $html= nl2br(htmlspecialchars($txt, ENT_QUOTES, 'UTF-8'));
    return [$sbj, $txt, $html];
}
