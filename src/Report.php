<?php

namespace GlpiPlugin\Tecnicomovel;

use Glpi\Application\View\TemplateRenderer;
use GLPIPDF;
use Ticket;

/**
 * Relatório de atendimento de um chamado, em PDF.
 *
 * Pode ir para o cliente, então acompanhamentos e tarefas privados (e os anexos deles)
 * ficam de fora, mesmo que o técnico possa vê-los.
 */
final class Report extends GLPIPDF
{
    private const BAND_HEIGHT  = 18;
    private const PHOTO_WIDTH  = 88;
    private const PHOTO_HEIGHT = 70;
    private const PHOTO_GAP    = 6;

    public static function render(Ticket $ticket): string
    {
        $entries = array_values(array_filter(
            TicketView::timeline($ticket),
            static fn(array $entry): bool => !$entry['private'] && $entry['kind'] !== 'validation'
        ));
        $entries = array_reverse($entries); // ordem em que aconteceu

        // Foto tirada numa pergunta do formulário leva o nome da pergunta na legenda.
        $form      = TemplateFormsBridge::describe($ticket);
        $questions = [];
        foreach ($form['answers'] ?? [] as $answer) {
            foreach ($answer['photos'] as $photo) {
                $questions[$photo['id']] = $answer['name'];
            }
        }

        $photos = [];
        $files  = [];
        foreach ($entries as &$entry) {
            // Só texto: imagens embutidas fariam o gerador de PDF buscar endereços externos.
            $entry['text'] = Text::fromHtml($entry['content']);
            foreach ($entry['documents'] as $document) {
                if ($document['is_image'] && self::isPrintable($document['path'])) {
                    $photos[] = $document + ['caption' => isset($questions[$document['id']])
                        ? $questions[$document['id']] . ', ' . $entry['date']
                        : $entry['author'] . ', ' . $entry['date']];
                } else {
                    $files[] = $document['name'];
                }
            }
        }
        unset($entry);

        $details         = TicketView::details($ticket);
        $details['text'] = Text::fromHtml($details['content']);

        $pdf = new self(['font' => 'dejavusans', 'font_size' => 9, 'margin_left' => 14, 'margin_right' => 14, 'margin_top' => self::BAND_HEIGHT + 6], null, "Chamado {$details['id']}");
        $pdf->writeHTML(TemplateRenderer::getInstance()->render('@tecnicomovel/report.html.twig', [
            'ticket'    => $details,
            'form'      => $form,
            'history'   => array_filter($entries, static fn(array $e): bool => in_array($e['kind'], ['followup', 'task'], true)),
            'solutions' => array_filter($entries, static fn(array $e): bool => $e['kind'] === 'solution'),
            'spent'     => Text::duration(array_sum(array_column($entries, 'seconds'))),
            'files'     => $files,
        ]));
        $pdf->photos($photos);

        return $pdf->Output('', 'S');
    }

    public function Header()
    {
        // O logo é branco: precisa da faixa escura para aparecer no papel.
        $this->Rect(0, 0, $this->getPageWidth(), self::BAND_HEIGHT, 'F', [], [13, 18, 27]);
        $this->Image(GLPI_ROOT . '/public/pics/logos/logo-GLPI-250-white.png', 14, 3, 0, self::BAND_HEIGHT - 6, 'PNG');
        $this->SetTextColor(255, 255, 255);
        $this->SetXY(14, 4);
        $this->SetFont('dejavusans', 'B', 10);
        $this->Cell(0, 5, 'Relatório de atendimento', 0, 2, 'R');
        $this->SetFont('dejavusans', '', 8);
        $this->Cell(0, 5, $this->title, 0, 0, 'R');
        $this->SetTextColor(0, 0, 0);
    }

    public function Footer()
    {
        $this->SetY(-12);
        $this->SetFont('dejavusans', '', 7);
        $this->Cell(0, 6, 'Gerado em ' . Text::dateTime($_SESSION['glpi_currenttime']), 0, 0, 'L');
        $this->Cell(0, 6, $this->getAliasRightShift() . $this->getAliasNumPage() . '/' . $this->getAliasNbPages(), 0, 0, 'R');
    }

    /** @param array<int, array<string, mixed>> $photos duas por linha */
    private function photos(array $photos): void
    {
        if ($photos === []) {
            return;
        }
        $row_height = self::PHOTO_HEIGHT + 10;
        $bottom     = $this->getPageHeight() - $this->getBreakMargin();
        if ($this->GetY() + 10 + $row_height > $bottom) {
            $this->AddPage();
        }
        $this->Ln(3);
        $this->writeHTML('<h2 style="color:#1d2b4a; font-size:11pt;">Fotos</h2>');

        $y = $this->GetY() + 3;
        foreach ($photos as $index => $photo) {
            $column = $index % 2;
            if ($index > 0 && $column === 0) {
                $y += $row_height;
            }
            if ($column === 0 && $y + $row_height > $bottom) {
                $this->AddPage();
                $y = $this->GetY();
            }
            $x = $this->getMargins()['left'] + $column * (self::PHOTO_WIDTH + self::PHOTO_GAP);
            $this->Image($photo['path'], $x, $y, self::PHOTO_WIDTH, self::PHOTO_HEIGHT, '', '', '', true, 150, '', false, false, 0, 'CM');
            $this->SetFont('dejavusans', '', 7);
            $this->SetXY($x, $y + self::PHOTO_HEIGHT + 1);
            $this->Cell(self::PHOTO_WIDTH, 5, $photo['caption'], 0, 0, 'C', false, '', 1);
        }
    }

    /** Formatos que o TCPDF desenha sem extensões extras. */
    private static function isPrintable(string $path): bool
    {
        $size = is_file($path) ? @getimagesize($path) : false;
        return $size !== false && in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF], true);
    }
}
