<?php
declare(strict_types=1);

/*
 * Mail helper for password reset links and email sign-in codes.
 *
 * Set mail.log_file (or FARM_MAIL_LOG) to write messages to a file instead of
 * sending them. This is useful for local checks and automated tests.
 */
final class FarmMail
{
    public static function send(array $config, string $to, string $subject, string $body, array $headers = []): bool
    {
        $to = trim(str_replace(["\r", "\n"], '', $to));
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $subject = trim(str_replace(["\r", "\n"], ' ', $subject));
        $mail = is_array($config['mail'] ?? null) ? $config['mail'] : [];
        $from = trim(str_replace(["\r", "\n"], '', (string) ($mail['from'] ?? '')));
        if ($from === '') {
            $from = trim((string) ($config['notifications']['from'] ?? ''));
        }
        if ($from === '' || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            $host = preg_replace('/[^A-Za-z0-9.-]/', '', (string) ($_SERVER['SERVER_NAME'] ?? 'localhost'));
            $from = 'noreply@' . ($host !== '' ? $host : 'localhost');
        }
        $fromName = trim(str_replace(["\r", "\n"], '', (string) ($mail['from_name'] ?? 'AgronomyTas')));
        if ($fromName === '') {
            $fromName = 'AgronomyTas';
        }

        $html = self::html($config, $subject, $body);

        $logFile = trim((string) ($mail['log_file'] ?? ''));
        if ($logFile !== '') {
            $entry = '[' . gmdate('c') . "]\n"
                . 'To: ' . $to . "\n"
                . 'From: ' . self::address($from, $fromName) . "\n"
                . 'Subject: ' . $subject . "\n\n"
                . $body . "\n\n---\n";
            return @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX) !== false;
        }

        $boundary = '=_AgronomyTas_' . bin2hex(random_bytes(12));
        $headerLines = [
            'From: ' . self::address($from, $fromName),
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];
        foreach ($headers as $name => $value) {
            $cleanName = trim(str_replace(["\r", "\n", ':'], '', (string) $name));
            $cleanValue = trim(str_replace(["\r", "\n"], '', (string) $value));
            if ($cleanName !== '' && $cleanValue !== '') {
                $headerLines[] = $cleanName . ': ' . $cleanValue;
            }
        }
        $message = '--' . $boundary . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . str_replace("\n", "\r\n", $body) . "\r\n\r\n"
            . '--' . $boundary . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . $html . "\r\n\r\n"
            . '--' . $boundary . "--\r\n";
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        return @mail($to, $encodedSubject, $message, implode("\r\n", $headerLines));
    }

    /** Branded HTML version of a plain text message. */
    private static function html(array $config, string $subject, string $body): string
    {
        $siteUrl = trim((string) ($config['site_url'] ?? ''));
        if ($siteUrl === '') {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
            $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
            $siteUrl = ($https ? 'https' : 'http') . '://' . $host . '/';
        }
        $logoUrl = rtrim($siteUrl, '/') . '/assets/icon-192.png';
        $paragraphs = preg_split('/\n{2,}/', trim($body)) ?: [];
        $htmlParts = [];
        foreach ($paragraphs as $paragraph) {
            $safe = htmlspecialchars($paragraph, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safe = preg_replace(
                '#(https?://[^\s<]+)#i',
                '<a href="$1" style="color:#2f5d8a;word-break:break-all;">$1</a>',
                $safe
            );
            $htmlParts[] = '<p style="margin:0 0 14px;">' . nl2br((string) $safe) . '</p>';
        }
        $title = htmlspecialchars($subject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title></head>'
            . '<body style="margin:0;padding:0;background:#edf1f5;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#1f2937;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#edf1f5;padding:24px 12px;">'
            . '<tr><td align="center">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#ffffff;border:1px solid #cbd5e1;border-radius:12px;">'
            . '<tr><td style="padding:20px 24px;border-bottom:1px solid #e2e8f0;">'
            . '<img src="' . htmlspecialchars($logoUrl, ENT_QUOTES) . '" alt="" width="36" height="36" style="vertical-align:middle;border-radius:8px;">'
            . '<span style="font-size:20px;font-weight:700;margin-left:10px;vertical-align:middle;color:#1f2937;">AgronomyTas</span>'
            . '</td></tr><tr><td style="padding:22px 24px;font-size:16px;line-height:1.55;">'
            . implode('', $htmlParts)
            . '</td></tr><tr><td style="padding:14px 24px;border-top:1px solid #e2e8f0;color:#526071;font-size:13px;">'
            . 'Sent by AgronomyTas. If you did not expect this message, you can ignore it.'
            . '</td></tr></table></td></tr></table></body></html>';
    }

    private static function address(string $email, string $name): string
    {
        if ($name === '') {
            return $email;
        }
        $encoded = '=?UTF-8?B?' . base64_encode($name) . '?=';
        return $encoded . ' <' . $email . '>';
    }
}
