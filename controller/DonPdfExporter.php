<?php

declare(strict_types=1);

final class DonPdfExporter
{
    public function export(array $donations, array $stats, array $filters): string
    {
        $statusLabels = [
            'en_attente' => 'En attente',
            'confirme' => 'Confirme',
            'annule' => 'Annule',
            'expire' => 'Expire',
        ];
        $lines = [
            'AGRILOOP - RAPPORT HISTORIQUE DES DONS',
            'Genere le ' . date('d/m/Y H:i'),
            'Filtres : statut=' . ($statusLabels[$filters['statut']] ?? 'Tous')
                . ' | dates=' . ($filters['date_from'] ?: '...') . ' -> ' . ($filters['date_to'] ?: '...')
                . ' | recherche=' . ($filters['q'] ?: 'aucune'),
            '',
            'Indicateurs : ' . (int) ($stats['total'] ?? 0) . ' dons, '
                . number_format((float) ($stats['quantite_totale'] ?? 0), 1, ',', ' ') . ' kg au total, '
                . (int) ($stats['confirmes'] ?? 0) . ' confirmes, '
                . (int) ($stats['en_attente'] ?? 0) . ' en attente, '
                . (int) ($stats['annules'] ?? 0) . ' annules, '
                . (int) ($stats['expires'] ?? 0) . ' expires.',
            '',
            $this->row(['ID', 'Retrait', 'Consommation', 'Produit', 'Association', 'Agriculteur', 'Quantite', 'Statut']),
            str_repeat('-', 111),
        ];

        foreach ($donations as $donation) {
            $lines[] = $this->row([
                '#' . $donation['id'],
                $this->formatDate($donation['date_retrait'] ?? null),
                $this->formatDate($donation['date_consommation'] ?? null),
                $donation['produit'] ?? '',
                $donation['association_nom'] ?? '',
                trim(($donation['agriculteur_prenom'] ?? '') . ' ' . ($donation['agriculteur_nom'] ?? '')),
                number_format((float) $donation['quantite'], 1, ',', ' ') . ' kg',
                $statusLabels[$donation['statut']] ?? (string) $donation['statut'],
            ]);
        }

        if (!$donations) {
            $lines[] = 'Aucun don ne correspond aux filtres selectionnes.';
        }

        return $this->render($lines);
    }

    private function row(array $values): string
    {
        $widths = [5, 10, 12, 16, 19, 18, 12, 11];
        $columns = [];
        foreach ($values as $index => $value) {
            $width = $widths[$index];
            $text = $this->singleLine((string) $value);
            if (mb_strlen($text) > $width) {
                $text = mb_substr($text, 0, $width - 1) . '.';
            }
            $columns[] = str_pad($text, $width);
        }

        return implode(' ', $columns);
    }

    private function singleLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function formatDate(mixed $date): string
    {
        if (!$date) {
            return '-';
        }

        $timestamp = strtotime((string) $date);
        return $timestamp === false ? '-' : date('d/m/Y', $timestamp);
    }

    private function render(array $lines): string
    {
        $pages = array_chunk($lines, 55);
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
        ];
        $pageReferences = [];

        foreach ($pages as $index => $pageLines) {
            $pageObject = 4 + ($index * 2);
            $contentObject = $pageObject + 1;
            $pageReferences[] = $pageObject . ' 0 R';

            $stream = "BT\n/F1 8 Tf\n40 800 Td\n11 TL\n";
            foreach ($pageLines as $line) {
                $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT', $line);
                if ($encoded === false) {
                    throw new RuntimeException('Impossible d encoder le texte du rapport PDF.');
                }
                $stream .= '(' . $this->escapePdfText($encoded) . ") Tj\nT*\n";
            }
            $stream .= "ET\n";

            $objects[$pageObject] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '
                . '/Resources << /Font << /F1 3 0 R >> >> /Contents ' . $contentObject . ' 0 R >>';
            $objects[$contentObject] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream';
        }

        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageReferences) . '] /Count ' . count($pages) . ' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $objectCount = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 " . $objectCount . "\n0000000000 65535 f \n";
        for ($number = 1; $number < $objectCount; $number++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$number] ?? 0);
        }
        $pdf .= "trailer\n<< /Size " . $objectCount . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n" . $xrefOffset . "\n%%EOF\n";

        return $pdf;
    }

    private function escapePdfText(string $text): string
    {
        return str_replace(["\\", "(", ")", "\r", "\n"], ["\\\\", "\\(", "\\)", ' ', ' '], $text);
    }
}
