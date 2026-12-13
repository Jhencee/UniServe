<?php
namespace App\Support;

/** Builds the compact UniServe ticket pass as a dependency-free PDF. */
class VisitTicketPdf
{
    private const W = 720;
    private const H = 460;
    private string $stream = '';

    public static function walkIn(array $ticket): string
    {
        $created = self::date($ticket['createdAt'] ?? null);
        $visitor = ($ticket['visitorType'] ?? 'Guest') === 'Student' ? 'Student' : 'Guest';
        if (!empty($ticket['isSenior'])) $visitor .= ' · Senior';
        if (!empty($ticket['isPWD'])) $visitor .= ' · PWD priority';

        return (new self)->render([
            'issued' => 'ISSUED', 'issuedAt' => $created,
            'number' => (string) ($ticket['visitId'] ?? ''),
            'service' => (string) ($ticket['serviceLabel'] ?? ''),
            'visitor' => $visitor,
            'stubLabel' => 'QUEUE', 'stubValue' => (string) ($ticket['number'] ?? ''),
            'fields' => [
                ['Queue number', (string) ($ticket['number'] ?? '')],
                ['Visit ID', (string) ($ticket['visitId'] ?? '')],
                ['Service', (string) ($ticket['serviceLabel'] ?? '')],
                ['Status', (string) ($ticket['status'] ?? 'Waiting')],
            ],
            'instructions' => 'Show this pass at the OSS counter when your queue number is called. Bring your required documents and valid ID.',
        ]);
    }

    public static function appointment(array $ticket): string
    {
        $hasSlot = !empty($ticket['date']) && !empty($ticket['time']);
        $scheduled = $hasSlot && in_array($ticket['status'] ?? 'Requested', ['Booked', 'Checked-in'], true);
        $reference = (string) ($ticket['code'] ?? $ticket['requestReference'] ?? 'Appointment request');
        $visitId = (string) ($ticket['visitId'] ?? '');
        $date = 'Pending';
        if ($hasSlot) {
            try { $date = \Carbon\CarbonImmutable::parse($ticket['date'].' '.$ticket['time'], 'Asia/Manila')->format('M j, Y - g:i A'); }
            catch (\Throwable) { $date = 'Pending'; }
            if (!$scheduled) $date .= ' (requested; pending approval)';
        }
        $nameParts = preg_split('/\s+/u', trim((string) ($ticket['name'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $maskedName = $nameParts ? $nameParts[0] : 'Visitor';
        if (count($nameParts) > 1 && preg_match('/^\p{L}/u', end($nameParts), $initial)) $maskedName .= ' '.$initial[0].'.';
        $visitor = (string) ($ticket['type'] ?? $ticket['visitorType'] ?? 'Guest');
        if ($visitor === 'Guest' && !empty($ticket['guestClass'])) $visitor .= ' - '.$ticket['guestClass'];
        if (!empty($ticket['isSenior']) && ($ticket['guestClass'] ?? '') !== 'Senior Citizen') $visitor .= ' - Senior citizen';
        if (!empty($ticket['isPWD'])) $visitor .= ' - PWD priority';
        $status = $scheduled ? 'Confirmed appointment' : 'Pending approval';
        $issuedAt = self::date($ticket['scheduledConfirmedAt'] ?? $ticket['createdAt'] ?? null);

        return (new self)->render([
            'issued' => $scheduled ? 'ISSUED' : 'REQUESTED', 'issuedAt' => $issuedAt,
            'pending' => !$scheduled, 'number' => $visitId ?: $reference,
            'service' => (string) ($ticket['service'] ?? $ticket['serviceLabel'] ?? ''),
            'visitor' => $visitor,
            'stubLabel' => $visitId ? 'VISIT ID' : 'REQUEST REFERENCE', 'stubValue' => $visitId ?: $reference,
            'fields' => [
                [$scheduled ? 'Scheduled' : 'Requested slot', $date],
                ['Reference', $reference],
                ['Visitor', $maskedName],
                ['Status', $status],
            ],
            'instructions' => $scheduled
                ? 'Show your Visit ID and required documents at the OSS counter. An Admin will check you in when you arrive. No queue number is issued for scheduled appointments.'
                : 'This request is pending staff approval. Wait for a confirmation email and Visit ID before travelling. Use your request reference to check for updates.',
        ]);
    }

    private static function date(mixed $value): string
    {
        try { return \Carbon\CarbonImmutable::parse($value ?? now())->setTimezone('Asia/Manila')->format('M j, Y · g:i A'); }
        catch (\Throwable) { return 'UniServe Student Services'; }
    }

    private function render(array $ticket): string
    {
        $x = 24; $top = 32; $w = 672; $h = 396; $stub = 66; $main = $w - $stub; $red = [0.50, 0, 0]; $dark = [0.36, 0, 0];
        $this->rect($x, $top, $main, 166, $red);
        $this->rect($x + $main, $top, $stub, $h, $red);
        $this->line($x + $main, $top, $x + $main, $top + $h, [1, 1, 1], [3, 4]);
        $this->line($x, $top + 166, $x + $main, $top + 166, [0.72, 0.72, 0.72], [4, 4]);
        $this->text($x + 20, $top + 22, 'UNISERVE  /  OFFICE OF STUDENT SERVICES', 8, true, [1, 1, 1]);
        $this->text($x + $main - 120, $top + 22, $ticket['issued'], 8, true, [1, 1, 1]);
        $this->text($x + $main - 120, $top + 36, $ticket['issuedAt'], 8, false, [0.96, 0.94, 0.94]);
        if (!empty($ticket['pending'])) $this->center($x + $main / 2, $top + 57, 'AWAITING SCHEDULE CONFIRMATION', 9, true, [1, 0.88, 0.68], $main - 36);
        $this->center($x + $main / 2, $top + 101, $ticket['number'], 30, true, [1, 1, 1], $main - 36);
        $this->center($x + $main / 2, $top + 128, strtoupper($ticket['service']), 10, true, [0.96, 0.94, 0.94], $main - 36);
        $this->center($x + $main / 2, $top + 149, $ticket['visitor'], 9, false, [1, 1, 1], $main - 36);

        $columnWidth = ($main - 56) / 2;
        foreach ($ticket['fields'] as $i => [$label, $value]) {
            $col = $i % 2; $row = intdiv($i, 2); $fieldX = $x + 24 + $col * ($columnWidth + 8); $fieldTop = $top + 190 + $row * 69;
            $this->text($fieldX, $fieldTop, strtoupper($label), 8, true, $red);
            $this->wrapped($fieldX, $fieldTop + 21, $value, $columnWidth, 11, true, [0.15, 0.15, 0.15], 2);
        }
        $this->line($x + 24, $top + 320, $x + $main - 24, $top + 320, [0.88, 0.89, 0.91], [2, 3]);
        $this->wrapped($x + 24, $top + 341, $ticket['instructions'], $main - 48, 8, false, [0.36, 0.39, 0.43], 3);
        $this->verticalText($x + $main + 34, $top + 111, $ticket['stubLabel'], 7, true);
        $this->verticalText($x + $main + 34, $top + 286, $ticket['stubValue'], 11, true);
        return $this->document();
    }

    private function rect(float $x, float $top, float $w, float $h, array $color): void
    {
        $this->stream .= $this->rgb($color).' rg '.self::n($x).' '.self::n(self::H - $top - $h).' '.self::n($w).' '.self::n($h)." re f\n";
    }

    private function line(float $x1, float $top1, float $x2, float $top2, array $color, array $dash): void
    {
        $this->stream .= $this->rgb($color).' RG ['.implode(' ', $dash).'] 0 d '.self::n($x1).' '.self::n(self::H - $top1).' m '.self::n($x2).' '.self::n(self::H - $top2)." l S [] 0 d\n";
    }

    private function text(float $x, float $top, string $value, float $size, bool $bold, array $color): void
    {
        $value = self::pdfText($value);
        $this->stream .= 'BT /'.($bold ? 'F2' : 'F1').' '.self::n($size).' Tf '.$this->rgb($color).' rg 1 0 0 1 '.self::n($x).' '.self::n(self::H - $top).' Tm ('.$value.") Tj ET\n";
    }

    private function center(float $cx, float $top, string $value, float $size, bool $bold, array $color, float $maxWidth): void
    {
        $value = self::clean($value);
        $value = $this->fit($value, $size, $maxWidth);
        $width = mb_strlen($value, '8bit') * $size * 0.53;
        $this->text($cx - $width / 2, $top, $value, $size, $bold, $color);
    }

    private function wrapped(float $x, float $top, string $value, float $maxWidth, float $size, bool $bold, array $color, int $maxLines): void
    {
        $value = trim(preg_replace('/\s+/u', ' ', self::clean($value)) ?? '');
        $words = preg_split('/\s+/', $value) ?: []; $lines = []; $line = '';
        foreach ($words as $word) {
            $next = $line === '' ? $word : $line.' '.$word;
            if ($line !== '' && mb_strlen($next, '8bit') * $size * 0.53 > $maxWidth) { $lines[] = $line; $line = $word; }
            else $line = $next;
        }
        if ($line !== '') $lines[] = $line;
        if (count($lines) > $maxLines) { $lines = array_slice($lines, 0, $maxLines); $lines[$maxLines - 1] = $this->fit($lines[$maxLines - 1].'…', $size, $maxWidth); }
        foreach ($lines as $i => $part) $this->text($x, $top + $i * ($size + 3), $part, $size, $bold, $color);
    }

    private function verticalText(float $x, float $top, string $value, float $size, bool $bold): void
    {
        $value = self::pdfText($this->fit(self::clean($value), $size, self::H - 60));
        $this->stream .= 'BT /'.($bold ? 'F2' : 'F1').' '.self::n($size).' Tf 1 0 0 1 1 1 Tm 0 1 -1 0 '.self::n($x).' '.self::n(self::H - $top).' Tm ('.$value.") Tj ET\n";
    }

    private function fit(string $value, float $size, float $maxWidth): string
    {
        $value = self::clean($value);
        while ($value !== '' && mb_strlen($value, '8bit') * $size * 0.53 > $maxWidth) $value = substr($value, 0, -1);
        return $value;
    }

    private static function clean(string $value): string
    {
        // Transliterate in PHP: Wasmer's PHP iconv rejects "ASCII//TRANSLIT//IGNORE",
        // which raised an ErrorException and failed every ticket-issuing request.
        $converted = preg_replace('/[^\x00-\x7F]/', '', \Illuminate\Support\Str::ascii($value)) ?? '';
        return preg_replace('/[\x00-\x1F\x7F]/', ' ', $converted) ?? '';
    }

    private static function pdfText(string $value): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::clean($value));
    }

    private function rgb(array $rgb): string
    {
        return implode(' ', array_map(self::n(...), $rgb));
    }

    private static function n(float|int $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    }

    private function document(): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::W.' '.self::H.'] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            '<< /Length '.strlen($this->stream)." >>\nstream\n".$this->stream."endstream",
        ];
        $pdf = "%PDF-1.4\n%UniServe Ticket\n"; $offsets = [0];
        foreach ($objects as $i => $object) { $offsets[] = strlen($pdf); $pdf .= ($i + 1)." 0 obj\n".$object."\nendobj\n"; }
        $xref = strlen($pdf); $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) $pdf .= sprintf("%010d 00000 n \n", $offset);
        return $pdf.'trailer << /Size '.(count($objects) + 1).' /Root 1 0 R >>'."\nstartxref\n".$xref."\n%%EOF\n";
    }
}
