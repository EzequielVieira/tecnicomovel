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

    /** @return CommonDBTM[] */
    public static function search(string $text, int $entities_id): array
    {
        global $DB;

        $text = trim($text);
        if ($text === '') {
            return [];
        }

        $found = [];
        foreach (array_keys(self::types()) as $itemtype) {
            $item  = new $itemtype();
            $table = $itemtype::getTable();
            $match = [];
            foreach (['name', 'otherserial', 'serial'] as $field) {
                if ($DB->fieldExists($table, $field)) {
                    $match["$table.$field"] = ['LIKE', '%' . addcslashes($text, '%_\\') . '%'];
                }
            }
            if ($match === []) {
                continue;
            }

            $where = [['OR' => $match], ...array_values(array_filter([$itemtype::getSystemSQLCriteria()]))];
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
            $rows = $DB->request(['SELECT' => "$table.id", 'FROM' => $table, 'WHERE' => $where, 'ORDER' => "$table.id", 'LIMIT' => self::LIMIT]);
            foreach ($rows as $row) {
                $loaded = self::load($itemtype, (int) $row['id']);
                if ($loaded !== null) {
                    $found[] = $loaded;
                }
                if (count($found) >= self::LIMIT) {
                    return $found;
                }
            }
        }
        return $found;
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
