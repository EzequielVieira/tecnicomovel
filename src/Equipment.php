<?php

namespace GlpiPlugin\Tecnicomovel;

use CommonDBTM;
use Dropdown;
use Item_Ticket;
use Ticket;

/**
 * Equipamentos que podem ser vinculados a chamados: busca e ficha.
 */
final class Equipment
{
    private const LIMIT = 30;

    /** @return array<class-string<CommonDBTM>, string> tipos que o perfil pode vincular e ver */
    private static function types(): array
    {
        $types = [];
        foreach (Ticket::getAllTypesForHelpdesk() as $itemtype => $label) {
            if (is_a($itemtype, CommonDBTM::class, true) && $itemtype::canView()) {
                $types[$itemtype] = $label;
            }
        }
        return $types;
    }

    /** Carrega o equipamento se o tipo for permitido e o usuário puder vê-lo. */
    public static function load(string $itemtype, int $id): ?CommonDBTM
    {
        $types = self::types();
        if (!isset($types[$itemtype]) || $id <= 0) {
            return null;
        }
        $item = new $itemtype();
        return $item->can($id, READ) && !$item->isDeleted() && !$item->isTemplate() ? $item : null;
    }

    /** @return array{itemtype: string, id: int, name: string, detail: string, url: string} */
    public static function describe(CommonDBTM $item): array
    {
        $detail = [$item::getTypeName(1)];
        if (!empty($item->fields['serial'])) {
            $detail[] = 'Série ' . $item->fields['serial'];
        }
        if (!empty($item->fields['otherserial'])) {
            $detail[] = 'Inventário ' . $item->fields['otherserial'];
        }
        $name = trim((string) ($item->fields['name'] ?? ''));
        return [
            'itemtype' => $item::class,
            'id'       => (int) $item->getID(),
            'name'     => $name !== '' ? $name : sprintf('%s %d', $item::getTypeName(1), $item->getID()),
            'detail'   => implode(' · ', $detail),
            'url'      => Url::equipment($item::class, (int) $item->getID()),
        ];
    }

    /**
     * Sem texto, lista os equipamentos já ao abrir a busca: primeiro os do local indicado
     * (o do chamado), depois os demais, por nome.
     *
     * @return CommonDBTM[]
     */
    public static function search(string $text, int $entities_id, int $locations_id = 0): array
    {
        $text  = trim($text);
        $found = [];
        $seen  = [];
        foreach ($text === '' && $locations_id > 0 ? [$locations_id, 0] : [0] as $location) {
            foreach (array_keys(self::types()) as $itemtype) {
                if (!self::collect($itemtype, $text, $entities_id, $location, $found, $seen)) {
                    return $found;
                }
            }
        }
        return $found;
    }

    /**
     * Junta a `$found` os itens de um tipo. Devolve false quando o limite foi atingido.
     *
     * @param class-string<CommonDBTM> $itemtype
     * @param CommonDBTM[] $found
     * @param array<string, int[]> $seen
     */
    private static function collect(string $itemtype, string $text, int $entities_id, int $location, array &$found, array &$seen): bool
    {
        global $DB;

        $item  = new $itemtype();
        $table = $itemtype::getTable();
        $where = array_values(array_filter([$itemtype::getSystemSQLCriteria()]));
        if ($text !== '') {
            $match = [];
            foreach (['name', 'otherserial', 'serial'] as $field) {
                if ($DB->fieldExists($table, $field)) {
                    $match["$table.$field"] = ['LIKE', '%' . addcslashes($text, '%_\\') . '%'];
                }
            }
            if ($match === []) {
                return true;
            }
            $where[] = ['OR' => $match];
        }
        if ($location > 0) {
            if (!$DB->fieldExists($table, 'locations_id')) {
                return true;
            }
            $where["$table.locations_id"] = $location;
        }
        if (($seen[$itemtype] ?? []) !== []) {
            $where[] = ['NOT' => ["$table.id" => $seen[$itemtype]]];
        }
        if ($item->maybeDeleted()) {
            $where["$table.is_deleted"] = 0;
        }
        if ($item->maybeTemplate()) {
            $where["$table.is_template"] = 0;
        }
        $entities = $item->isEntityAssign()
            ? getEntitiesRestrictCriteria($table, '', $entities_id, $item->maybeRecursive())
            : [];
        if ($entities !== []) {
            $where[] = $entities;
        }
        $order = $text === '' && $DB->fieldExists($table, 'name') ? "$table.name" : "$table.id";
        $rows  = $DB->request(['SELECT' => "$table.id", 'FROM' => $table, 'WHERE' => $where, 'ORDER' => $order, 'LIMIT' => self::LIMIT]);
        foreach ($rows as $row) {
            $seen[$itemtype][] = (int) $row['id'];
            $loaded = self::load($itemtype, (int) $row['id']);
            if ($loaded !== null) {
                $found[] = $loaded;
            }
            if (count($found) >= self::LIMIT) {
                return false;
            }
        }
        return true;
    }

    /** @return array<string, mixed> */
    public static function page(CommonDBTM $item): array
    {
        global $DB;

        $fields = $item->fields;
        $info   = array_filter([
            'Tipo'       => $item::getTypeName(1),
            'Inventário' => $fields['otherserial'] ?? '',
            'Série'      => $fields['serial'] ?? '',
            'Localização' => ($fields['locations_id'] ?? 0) > 0 ? Dropdown::getDropdownName('glpi_locations', $fields['locations_id']) : '',
            'Situação'   => ($fields['states_id'] ?? 0) > 0 ? Dropdown::getDropdownName('glpi_states', $fields['states_id']) : '',
            'Usuário'    => ($fields['users_id'] ?? 0) > 0 ? getUserName($fields['users_id']) : ($fields['contact'] ?? ''),
        ]);

        $cards = [];
        $rows  = $DB->request([
            'SELECT'     => 'glpi_tickets.id',
            'FROM'       => Item_Ticket::getTable(),
            'INNER JOIN' => ['glpi_tickets' => ['ON' => ['glpi_tickets' => 'id', Item_Ticket::getTable() => 'tickets_id']]],
            'WHERE'      => [
                Item_Ticket::getTable() . '.itemtype' => $item::class,
                Item_Ticket::getTable() . '.items_id' => $item->getID(),
                'glpi_tickets.is_deleted'             => 0,
                'glpi_tickets.status'                 => Ticket::getNotSolvedStatusArray(),
            ],
            'ORDER'      => 'glpi_tickets.date DESC',
            'LIMIT'      => 50,
        ]);
        foreach ($rows as $row) {
            $ticket = new Ticket();
            if ($ticket->can((int) $row['id'], READ)) {
                $cards[] = TicketList::card($ticket);
            }
        }

        return ['equipment' => self::describe($item), 'info' => $info, 'cards' => $cards];
    }
}
