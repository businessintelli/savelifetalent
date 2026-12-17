<?php
/*
 * Optional settings for send.php.
 * Copy this file to send-config.php (same folder as send.php) and fill in what you need.
 * send-config.php is ignored by Git, so passwords never end up in your repository.
 */
return [
    'to'   => 'info@savelifetalent.com',      // where submissions are emailed
    'from' => 'no-reply@savelifetalent.com',  // sender shown on the email (your domain)

    // To keep emails out of junk, send through your real mailbox.
    // Examples:
    //   Microsoft 365:  host smtp.office365.com, port 587, secure tls
    //   Google Workspace: host smtp.gmail.com, port 587, secure tls (use an App Password)
    //   Plesk mailbox:  host mail.savelifetalent.com, port 587, secure tls
    // Cloudflare Turnstile secret key (Cloudflare dashboard -> Turnstile -> your widget).
    'turnstile_secret' => '',

    // When you use SMTP, set 'from' above to the same mailbox as 'user' (most providers require it).
    'smtp' => [
        'host'   => '',
        'port'   => 587,
        'secure' => 'tls',
        'user'   => '',   // e.g. info@savelifetalent.com
        'pass'   => '',
    ],
];
