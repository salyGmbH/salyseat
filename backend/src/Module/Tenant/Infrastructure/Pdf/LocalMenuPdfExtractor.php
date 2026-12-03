<?php

declare(strict_types=1);

namespace App\Module\Tenant\Infrastructure\Pdf;

use App\Module\Tenant\Application\Menu\MenuPdfExtractorInterface;
use App\Module\Tenant\Application\Menu\MenuTextParser;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Liest Speisekarten-PDFs komplett lokal aus — keine Daten verlassen den Server.
 *
 *  1. pdftotext (Poppler): Text-PDFs (aus Word, Canva-Text, Druckprogramm) — schnell, genau.
 *  2. Kein/kaum Text gefunden (Bild-PDF, Scan) → pdftoppm rendert die Seiten als Bild,
 *     Tesseract-OCR (deutsch + englisch) erkennt den Text.
 *  3. MenuTextParser macht daraus Rubriken/Gerichte/Preise (Vorschlag zum Prüfen).
 *
 * Benötigt im PHP-Image: poppler-utils, tesseract-ocr, tesseract-ocr-deu (docker/php/Dockerfile).
 */
final class LocalMenuPdfExtractor implements MenuPdfExtractorInterface
{
    /** OCR ist teuer (CPU, ~2–10 s/Seite) — Speisekarten haben selten mehr Seiten. */
    private const MAX_OCR_PAGES = 12;

    /** Unter so vielen Buchstaben gilt das PDF als Bild-PDF. */
    private const MIN_TEXT_LETTERS = 40;

    /** Render-Auflösungen für die OCR (siehe extract()). */
    private const OCR_DPIS = [300, 400];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    public function isAvailable(): bool
    {
        $finder = new ExecutableFinder();

        return $finder->find('pdftotext') !== null
            && $finder->find('pdftoppm') !== null
            && $finder->find('tesseract') !== null;
    }

    public function extract(string $pdfBinary, array $allergenKeys): array
    {
        if (!$this->isAvailable()) {
            throw new \DomainException('Der PDF-Import ist auf diesem Server nicht eingerichtet.');
        }

        $fs  = new Filesystem();
        $dir = sys_get_temp_dir() . '/menu-import-' . bin2hex(random_bytes(8));
        $fs->mkdir($dir, 0700);

        try {
            $pdf = $dir . '/menu.pdf';
            file_put_contents($pdf, $pdfBinary);

            $text = $this->run(['pdftotext', '-enc', 'UTF-8', $pdf, '-'], 60);
            $usedOcr = false;

            if (mb_strlen(preg_replace('/[^\p{L}]/u', '', $text) ?? '') >= self::MIN_TEXT_LETTERS) {
                $sections = MenuTextParser::parse($text);
            } else {
                // Bild-PDF: zwei Auflösungen — je nach Schriftgröße/Kontrast verliert jede
                // andere Zeilen (z. B. Webseiten-Screenshots mit hellgrauer Schrift).
                // Es gewinnt das Ergebnis mit mehr erkannten Preisen bzw. Gerichten.
                $usedOcr  = true;
                $sections = [];
                $best     = [-1, -1];
                foreach (self::OCR_DPIS as $dpi) {
                    $candidate = MenuTextParser::parse($this->ocr($pdf, $dir, $dpi), ocr: true);
                    $score     = self::score($candidate);
                    if ($score > $best) {
                        $best     = $score;
                        $sections = $candidate;
                    }
                }
                $text = '';
            }

            $this->logger->info('Speisekarten-PDF lokal ausgelesen', [
                'ocr'      => $usedOcr,
                'chars'    => $usedOcr ? null : mb_strlen($text),
                'sections' => count($sections),
            ]);

            return $sections;
        } finally {
            $fs->remove($dir);
        }
    }

    /** [Gerichte mit Preis, Gerichte gesamt] — höher ist besser. */
    private static function score(array $sections): array
    {
        $priced = 0;
        $total  = 0;
        foreach ($sections as $s) {
            foreach ($s['dishes'] as $d) {
                $total++;
                $priced += $d['price'] !== '' ? 1 : 0;
            }
        }

        return [$priced, $total];
    }

    private function ocr(string $pdf, string $dir, int $dpi): string
    {
        // Bewusst in FARBE rendern: Graustufen (-gray) machen kontrastarme Karten
        // (hellgrau auf beige) für Tesseract unlesbar — dessen eigene Binarisierung
        // kommt mit dem Farbbild deutlich besser zurecht.
        $prefix = $dir . '/page' . $dpi;
        $this->run(['pdftoppm', '-r', (string) $dpi, '-png', '-l', (string) self::MAX_OCR_PAGES, $pdf, $prefix], 120);

        $pages = glob($prefix . '*.png') ?: [];
        sort($pages, SORT_NATURAL);
        if ($pages === []) {
            throw new \DomainException('Die PDF konnte nicht gelesen werden (beschädigt oder passwortgeschützt?).');
        }

        $text = '';
        foreach ($pages as $page) {
            // --psm 4: eine Textspalte mit unterschiedlich großen Zeilen — passt zu den
            // meisten Speisekarten besser als die automatische Seitenaufteilung.
            $text .= $this->run(['tesseract', $page, 'stdout', '-l', 'deu+eng', '--psm', '4'], 90) . "\n";
        }

        return $text;
    }

    /** @param list<string> $cmd */
    private function run(array $cmd, int $timeout): string
    {
        $process = new Process($cmd, null, ['OMP_THREAD_LIMIT' => '1'], null, $timeout);
        try {
            $process->run();
        } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException) {
            throw new \DomainException('Das Auslesen hat zu lange gedauert. Bitte eine kleinere PDF oder weniger Seiten hochladen.');
        }

        if (!$process->isSuccessful()) {
            $this->logger->warning('Speisekarten-Import: Werkzeug fehlgeschlagen', [
                'cmd'    => $cmd[0],
                'stderr' => mb_substr($process->getErrorOutput(), 0, 500),
            ]);
            throw new \DomainException('Die PDF konnte nicht gelesen werden (beschädigt oder passwortgeschützt?).');
        }

        return $process->getOutput();
    }
}
