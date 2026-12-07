<?php

namespace GlpiPlugin\Tecnicomovel;

use GlpiPlugin\Templateforms\Question;
use GlpiPlugin\Templateforms\TicketForm;
use Plugin;
use Ticket;

/**
 * Único ponto de contato com o plugin opcional `templateforms`. Sem ele, o resto do
 * plugin se comporta como se nenhum chamado tivesse formulário.
 */
final class TemplateFormsBridge
{
    private static function form(int $tickets_id): ?TicketForm
    {
        return Plugin::isPluginActive('templateforms') && class_exists(TicketForm::class)
            ? TicketForm::getForTicket($tickets_id)
            : null;
    }

    /** @return array{answers: array<int, array<string, mixed>>, answered: int, total: int, pending: string[], blocks: bool, can_answer: bool}|null */
    public static function describe(Ticket $ticket): ?array
    {
        $form = self::form((int) $ticket->getID());
        if ($form === null) {
            return null;
        }
        $answers = array_map(
            static fn(array $row): array => [
                'id'          => (int) $row['id'],
                'name'        => $row['name'],
                'description' => $row['description'],
                'type'        => $row['type'],
                'options'     => Question::decodeOptions($row['options']),
                'mandatory'   => (bool) $row['is_mandatory'],
                'value'       => $row['value'],
            ],
            $form->getAnswers()
        );
        return [
            'answers'    => $answers,
            'answered'   => count(array_filter($answers, static fn(array $a): bool => $a['value'] !== null)),
            'total'      => count($answers),
            'pending'    => $form->getPendingMandatory(),
            'blocks'     => (bool) $form->fields['is_blocking'],
            'can_answer' => TicketForm::canAnswer($ticket),
        ];
    }

    public static function countPending(int $tickets_id): int
    {
        $form = self::form($tickets_id);
        return $form === null ? 0 : count($form->getPendingMandatory());
    }

    public static function canAnswer(Ticket $ticket): bool
    {
        return self::form((int) $ticket->getID()) !== null && TicketForm::canAnswer($ticket);
    }

    /**
     * @param array<int|string, mixed> $values
     * @return array{saved: int, invalid: string[]}
     */
    public static function save(Ticket $ticket, array $values): array
    {
        return self::form((int) $ticket->getID())->saveAnswers($values);
    }
}
