<?php
declare(strict_types=1);

// Replaces MailApp. Uses PHP mail() (Plesk's local sendmail/Postfix), sent
// from the mailbox set in config ('mail_from', e.g. noreply@material.rdf.or.th).
// Create that mailbox in Plesk → Mail and enable SPF/DKIM so mail isn't junked.
function send_mail(array $to, string $subject, string $body): bool
{
    $to = array_values(array_filter(array_map('trim', $to), 'is_valid_email'));
    if (!$to) return false;
    $from = (string)(app_config()['mail_from'] ?? '');
    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
    ];
    if ($from !== '' && is_valid_email($from)) {
        $headers[] = 'From: =?UTF-8?B?' . base64_encode('ระบบครุภัณฑ์ RDF') . '?= <' . $from . '>';
    }
    try {
        return @mail(
            implode(', ', $to),
            '=?UTF-8?B?' . base64_encode($subject) . '?=',
            chunk_split(base64_encode($body)),
            implode("\r\n", $headers),
            $from !== '' && is_valid_email($from) ? '-f' . $from : ''
        );
    } catch (Throwable $e) {
        return false;
    }
}
