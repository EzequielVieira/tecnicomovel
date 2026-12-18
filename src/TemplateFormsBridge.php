<?php

namespace GlpiPlugin\Tecnicomovel;

use GlpiPlugin\Templateforms\Answer;
use GlpiPlugin\Templateforms\Photos;
use GlpiPlugin\Templateforms\Question;
use GlpiPlugin\Templateforms\TicketForm;
use InvalidArgumentException;
use Plugin;
use Ticket;

/**
 * Único ponto de contato com o plugin opcional `templateforms`. Sem ele, o resto do
 * plugin se comporta como se nenhum chamado tivesse formulário.
 *
 * Observação, fotos, Sim/Não e faixa de valores exigem o templateforms 1.1.0; com a
 * versão 1.0.0 o formulário funciona como antes.
 */
final class TemplateFormsBridge
{
    private static function form(int $tickets_id): ?TicketForm
    {
        return Plugin::isPluginActive('templateforms') && class_exists(TicketForm::class)
            ? TicketForm::getForTicket($tickets_id)
            : null;
    }

    /** templateforms 1.1.0 ou mais novo. */
    private static function extended(): bool
    {
        return class_exists(Photos::class) && method_exists(TicketForm::class, 'addPhotos');
    }

    /** @return array<string, mixed>|null formulário do chamado, pronto para a tela */
    public static function describe(Ticket $ticket): ?array
    {
        $form = self::form((int) $ticket->getID());
        if ($form === null) {
            return null;
        }
        $extended   = self::extended();
        $can_answer = TicketForm::canAnswer($ticket);
        $can_attach = $extended && TicketForm::canAttach($ticket);
        $photos     = $extended ? Photos::forForm($form) : [];

        $answers = [];
        foreach ($form->getAnswers() as $row) {
            $id     = (int) $row['id'];
            $mode   = $extended ? (int) $row['photos'] : 0;
            $list   = array_map(static fn(array $photo): array => [
                'id'         => $photo['id'],
                'name'       => $photo['filename'] ?: $photo['name'],
                'url'        => Url::document($photo['id'], (int) $ticket->getID()),
                'is_image'   => $photo['is_image'],
                'can_remove' => TicketForm::canRemovePhoto($ticket, $photo),
            ], $photos[$id] ?? []);
            $answers[] = [
                'id'          => $id,
                'name'        => $row['name'],
                'description' => $row['description'],
                'type'        => $row['type'],
                'options'     => Question::decodeOptions($row['options']),
                'mandatory'   => (bool) $row['is_mandatory'],
                'value'       => $row['value'],
                'shown'       => self::shown($row),
                'input'       => $row['type'] === 'number' && $row['value'] !== null ? str_replace('.', ',', (string) $row['value']) : $row['value'],
                'unit'        => $extended ? (string) $row['unit'] : '',
                'min'         => $extended && $row['min_value'] !== null ? (float) $row['min_value'] : null,
                'max'         => $extended && $row['max_value'] !== null ? (float) $row['max_value'] : null,
                'range'       => $extended ? self::comma(Answer::rangeLabel($row)) : '',
                'alert'       => $extended ? (string) $row['alert_value'] : '',
                'nonconform'  => $extended && Answer::isNonConform($row),
                'allow_note'  => $extended && (bool) $row['allow_note'],
                'note'        => $extended ? $row['note'] : null,
                'photos_mode' => $mode,
                'photos'      => $list,
                'missing'     => ($row['is_mandatory'] && $row['value'] === null)
                    || ($mode === 2 && $list === []),
            ];
        }

        return self::summary($form) + [
            'answers'    => $answers,
            'blocks'     => (bool) $form->fields['is_blocking'],
            'can_answer' => $can_answer,
            'can_attach' => $can_attach,
            'extended'   => $extended,
        ];
    }

    /**
     * Situação do formulário, para a lista e para a resposta de cada gravação.
     *
     * @return array{answered: int, total: int, pending: string[], nonconform: string[]}
     */
    private static function summary(TicketForm $form): array
    {
        $answers = $form->getAnswers();
        return [
            'answered'   => count(array_filter($answers, static fn(array $a): bool => $a['value'] !== null)),
            'total'      => count($answers),
            'pending'    => $form->getPendingMandatory(),
            'nonconform' => self::extended() ? $form->getNonConformities() : [],
        ];
    }

    /** @return array{answered: int, total: int, pending: string[], nonconform: string[]}|null */
    public static function status(int $tickets_id): ?array
    {
        $form = self::form($tickets_id);
        return $form === null ? null : self::summary($form);
    }

    /** Formulários com não conformidade: exige o templateforms 1.1.0 ou mais novo. */
    public static function available(): bool
    {
        return Plugin::isPluginActive('templateforms') && class_exists(TicketForm::class) && self::extended();
    }

    /**
     * Quantos itens não conformes cada chamado tem, numa consulta só (para o painel do gestor).
     *
     * @param int[] $tickets_ids
     * @return array<int, int> só os chamados com algum item não conforme
     */
    public static function nonConformByTicket(array $tickets_ids): array
    {
        global $DB;

        if ($tickets_ids === [] || !self::available()) {
            return [];
        }
        $forms   = TicketForm::getTable();
        $answers = Answer::getTable();
        $result  = [];
        foreach (array_chunk(array_values(array_unique($tickets_ids)), 1000) as $chunk) {
            $rows = $DB->request([
                'SELECT'     => ["$forms.tickets_id", "$answers.type", "$answers.value", "$answers.alert_value", "$answers.min_value", "$answers.max_value"],
                'FROM'       => $answers,
                'INNER JOIN' => [$forms => ['ON' => [$forms => 'id', $answers => 'plugin_templateforms_ticketforms_id']]],
                'WHERE'      => [
                    "$forms.tickets_id" => $chunk,
                    "$answers.type"     => ['yesno', 'number'],
                    'NOT'               => ["$answers.value" => null],
                ],
            ]);
            foreach ($rows as $row) {
                if (Answer::isNonConform($row)) {
                    $id          = (int) $row['tickets_id'];
                    $result[$id] = ($result[$id] ?? 0) + 1;
                }
            }
        }
        return $result;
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
     * @param array<int|string, mixed> $notes
     * @return array{saved: int, invalid: string[]}
     */
    public static function save(Ticket $ticket, array $values, array $notes = []): array
    {
        $form = self::form((int) $ticket->getID());
        return self::extended() ? $form->saveAnswers($values, $notes) : $form->saveAnswers($values);
    }

    /**
     * @param array{_filename?: string[], _prefix_filename?: string[]} $upload
     *
     * @throws Refused
     */
    public static function addPhotos(Ticket $ticket, int $answers_id, array $upload): int
    {
        if (!self::extended()) {
            throw new Refused('Atualize o plugin de formulários para enviar fotos nas perguntas.');
        }
        if (!TicketForm::canAttach($ticket)) {
            throw new Refused('Seu perfil não permite anexar fotos a este chamado.');
        }
        try {
            return self::form((int) $ticket->getID())->addPhotos($answers_id, $upload);
        } catch (InvalidArgumentException $exception) {
            throw new Refused($exception->getMessage());
        }
    }

    /** @throws Refused */
    public static function removePhoto(Ticket $ticket, int $answers_id, int $documents_id): void
    {
        $form = self::extended() ? self::form((int) $ticket->getID()) : null;
        $photo = null;
        foreach ($form === null ? [] : (Photos::forForm($form)[$answers_id] ?? []) as $candidate) {
            if ($candidate['id'] === $documents_id) {
                $photo = $candidate;
            }
        }
        if ($photo === null) {
            throw new Refused('Esta foto não está mais na pergunta.');
        }
        if (!TicketForm::canRemovePhoto($ticket, $photo)) {
            throw new Refused('Só quem enviou a foto pode removê-la.');
        }
        $form->removePhoto($answers_id, $documents_id);
    }

    /**
     * Resposta como texto, para leitura e para o relatório.
     *
     * @param array<string, mixed> $row
     */
    private static function shown(array $row): string
    {
        $value = $row['value'];
        return match (true) {
            $row['type'] === 'checkbox' => $value ? 'Sim' : 'Não',
            $value === null             => '',
            $row['type'] === 'date'     => date('d/m/Y', (int) strtotime((string) $value)),
            $row['type'] === 'number'   => trim(str_replace('.', ',', (string) $value) . ' ' . ($row['unit'] ?? '')),
            $row['type'] === 'yesno'    => ['yes' => 'Sim', 'no' => 'Não', 'na' => 'Não se aplica'][$value] ?? (string) $value,
            default                     => (string) $value,
        };
    }

    /** O Técnico Móvel é em português: vírgula decimal, mesmo que o GLPI do usuário use ponto. */
    private static function comma(string $text): string
    {
        return (string) preg_replace('/(\d)\.(\d)/', '$1,$2', $text);
    }
}
