<?php

namespace GlpiPlugin\Tecnicomovel;

use Config;
use RequestType;
use Ticket;
use TicketTemplate;

/**
 * O que o gestor define em Configurar > Plug-ins > Técnico Móvel. Fica na tabela de
 * configuração do próprio GLPI; o plugin continua sem tabelas.
 */
final class Settings
{
    private const CONTEXT = 'plugin:tecnicomovel';

    /** Ao solucionar, o chamado fica solucionado e segue a regra de fechamento do GLPI. */
    public const SOLVE = 'solve';
    /** Ao solucionar, o app também fecha o chamado. */
    public const CLOSE = 'close';
    /** O técnico escolhe, na hora de solucionar, se fecha o chamado. */
    public const CHOOSE = 'choose';

    public const MODES = [
        self::SOLVE  => 'Só solucionar. O requerente aprova, ou o GLPI fecha pela regra da entidade.',
        self::CLOSE  => 'Solucionar e fechar o chamado.',
        self::CHOOSE => 'O técnico escolhe, ao solucionar, se fecha o chamado.',
    ];

    public static function closeMode(): string
    {
        $mode = (string) (self::values()['close_mode'] ?? '');
        return isset(self::MODES[$mode]) ? $mode : self::SOLVE;
    }

    /**
     * Origens da requisição cujos modelos não aparecem em Novo chamado. Enquanto o gestor
     * não escolher, valem as origens com "prev" no nome (Preventiva, PREV).
     *
     * @return int[]
     */
    public static function hiddenRequestTypes(): array
    {
        $stored = self::values()['hidden_requesttypes'] ?? null;
        if ($stored === null || $stored === '') {
            return array_keys(array_filter(self::requestTypes(), static fn(string $name): bool => stripos($name, 'prev') !== false));
        }
        return array_values(array_filter(array_map('intval', json_decode((string) $stored, true) ?: [])));
    }

    /** @param int[] $requesttypes */
    public static function save(string $mode, array $requesttypes): void
    {
        $valid = array_keys(self::requestTypes());
        Config::setConfigurationValues(self::CONTEXT, [
            'close_mode'          => isset(self::MODES[$mode]) ? $mode : self::SOLVE,
            'hidden_requesttypes' => json_encode(array_values(array_intersect(array_map('intval', $requesttypes), $valid))),
        ]);
    }

    /** Apaga a configuração, ao desinstalar. */
    public static function forget(): void
    {
        (new Config())->deleteConfigurationValues(self::CONTEXT, ['close_mode', 'hidden_requesttypes']);
    }

    /** @return array<int, string> */
    public static function requestTypes(): array
    {
        global $DB;

        $types = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => RequestType::getTable(), 'ORDER' => 'name']) as $row) {
            $types[(int) $row['id']] = (string) $row['name'];
        }
        return $types;
    }

    /**
     * Modelos de chamado que trazem uma das origens escondidas.
     *
     * @return int[]
     */
    public static function hiddenTemplates(): array
    {
        global $DB;

        $hidden = self::hiddenRequestTypes();
        $field  = array_search('requesttypes_id', TicketTemplate::getAllowedFields(true, true), true);
        if ($hidden === [] || $field === false) {
            return [];
        }
        $rows = $DB->request([
            'SELECT' => 'tickettemplates_id',
            'FROM'   => 'glpi_tickettemplatepredefinedfields',
            'WHERE'  => ['num' => $field, 'value' => array_map('strval', $hidden)],
        ]);
        return array_map(static fn(array $row): int => (int) $row['tickettemplates_id'], iterator_to_array($rows, false));
    }

    /** Se o usuário pode levar este chamado de solucionado a fechado. */
    public static function canClose(Ticket $ticket): bool
    {
        return Ticket::isAllowedStatus(Ticket::SOLVED, Ticket::CLOSED) && $ticket->canUpdateItem();
    }

    /** @return array<string, mixed> */
    private static function values(): array
    {
        return Config::getConfigurationValues(self::CONTEXT, ['close_mode', 'hidden_requesttypes']);
    }
}
