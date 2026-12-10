<?php

namespace GlpiPlugin\Tecnicomovel;

use Dropdown;
use Html;
use ITILCategory;
use Location;
use Session;
use Ticket;
use TicketTemplate;
use User;

/**
 * Abertura de chamado, seguindo o modelo do GLPI: campos obrigatórios, ocultos,
 * somente leitura e valores predefinidos.
 */
final class NewTicket
{
    /** Campos do modelo que a tela móvel sabe preencher. */
    private const SUPPORTED = [
        'name', 'content', 'type', 'itilcategories_id', 'urgency', 'locations_id',
        '_users_id_requester', '_users_id_assign', 'items_id', '_documents_id',
    ];

    private const RELATIVE_DATES = ['date', 'time_to_resolve', 'time_to_own', 'internal_time_to_resolve', 'internal_time_to_own'];

    /**
     * Modelos disponíveis na entidade, menos os das origens que o gestor escondeu
     * (as preventivas, que a recorrência já abre sozinha).
     *
     * @return array<int, string>
     */
    public static function templates(int $entities_id): array
    {
        global $DB;

        $where  = getEntitiesRestrictCriteria(TicketTemplate::getTable(), '', $entities_id, true);
        $hidden = Settings::hiddenTemplates();
        if ($hidden !== []) {
            $where[] = ['NOT' => ['id' => $hidden]];
        }
        $rows = $DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => TicketTemplate::getTable(),
            'WHERE'  => $where,
            'ORDER'  => 'name',
        ]);
        return array_column(iterator_to_array($rows), 'name', 'id');
    }

    /**
     * Regras dos campos para a combinação de entidade, modelo, tipo e categoria.
     *
     * @return array<string, mixed>
     */
    public static function rules(int $entities_id, int $templates_id, int $type, int $categories_id): array
    {
        $template = self::template($entities_id, $templates_id, $type, $categories_id);
        $defaults = Ticket::getDefaultValues($entities_id);
        $values   = array_intersect_key(
            array_replace($defaults, ['type' => $type], self::predefined($template)),
            array_flip(self::SUPPORTED)
        );

        $names       = $template->getAllowedFieldsNames(true);
        $mandatory   = array_diff_key($template->mandatory, $template->hidden);
        $unsupported = [];
        foreach ($mandatory as $field => $option) {
            $value = $template->predefined[$field] ?? $defaults[$field] ?? null;
            if (!in_array($field, self::SUPPORTED, true) && (empty($value) || $value === 'NULL')) {
                $unsupported[] = $names[$option] ?? $field;
            }
        }

        $requester = (int) (is_array($values['_users_id_requester']) ? reset($values['_users_id_requester']) : $values['_users_id_requester']);
        $content   = Text::fromHtml((string) ($values['content'] ?? ''));
        $category  = (int) ($values['itilcategories_id'] ?? 0);
        $location  = (int) ($values['locations_id'] ?? 0);

        return [
            'mandatory'   => array_keys($mandatory),
            'hidden'      => array_keys($template->hidden),
            'readonly'    => array_keys($template->readonly),
            'unsupported' => $unsupported,
            'predefined'  => array_values(array_intersect(array_keys($template->predefined), self::SUPPORTED)),
            'values'      => [
                'name'                => (string) ($values['name'] ?? ''),
                'content'             => $content,
                'type'                => (int) $values['type'],
                'urgency'             => (int) $values['urgency'],
                'itilcategories_id'   => ['id' => $category, 'text' => $category > 0 ? Dropdown::getDropdownName('glpi_itilcategories', $category) : ''],
                'locations_id'        => ['id' => $location, 'text' => $location > 0 ? Dropdown::getDropdownName('glpi_locations', $location) : ''],
                '_users_id_requester' => ['id' => $requester, 'text' => $requester > 0 ? getUserName($requester) : ''],
            ],
        ];
    }

    public static function canAssignToMe(): bool
    {
        return Session::haveRightsOr(Ticket::$rightname, [Ticket::OWN, Ticket::STEAL, Ticket::ASSIGN]);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files resultado de Uploads::collect()
     */
    public static function create(array $post, array $files): int
    {
        $entities_id  = (int) ($post['entities_id'] ?? $_SESSION['glpiactive_entity']);
        $type         = (int) ($post['type'] ?? 0);
        $category     = self::checkedDropdown(ITILCategory::class, (int) ($post['itilcategories_id'] ?? 0), $entities_id);
        $templates_id = (int) ($post['template'] ?? 0);
        if (!Session::haveAccessToEntity($entities_id)) {
            throw new Refused('Você não tem acesso a esta entidade.');
        }
        if (!in_array($type, [Ticket::INCIDENT_TYPE, Ticket::DEMAND_TYPE], true)) {
            throw new Refused('Escolha o tipo do chamado.');
        }

        $template = self::template($entities_id, $templates_id, $type, $category);

        $sent = [
            'name'                => trim((string) ($post['name'] ?? '')),
            'content'             => Text::toHtml((string) ($post['content'] ?? '')),
            'type'                => $type,
            'itilcategories_id'   => $category,
            'urgency'             => (int) ($post['urgency'] ?? 3),
            'locations_id'        => self::checkedDropdown(Location::class, (int) ($post['locations_id'] ?? 0), $entities_id),
            '_users_id_requester' => self::checkedUser((int) ($post['_users_id_requester'] ?? 0)),
            'items_id'            => self::checkedEquipment((array) ($post['equipment'] ?? [])),
        ];
        // Campo oculto ou somente leitura fica com o valor do modelo, não com o enviado.
        $sent = array_diff_key($sent, $template->hidden, $template->readonly);

        $predefined = self::predefined($template);
        $input      = array_replace(
            Ticket::getDefaultValues($entities_id),
            ['type' => $type, 'itilcategories_id' => $category],
            $predefined,
            $sent
        );
        $input['entities_id'] = $entities_id;
        // Descrição intocada: mantém a formatação original do modelo.
        if (
            isset($predefined['content'], $sent['content'])
            && self::plain($predefined['content']) === self::plain($sent['content'])
        ) {
            $input['content'] = $predefined['content'];
        }
        if (!isset($template->hidden['_users_id_assign']) && !isset($template->readonly['_users_id_assign'])) {
            $input['_users_id_assign'] = !empty($post['assign_me']) && self::canAssignToMe()
                ? (int) Session::getLoginUserID()
                : ($predefined['_users_id_assign'] ?? 0);
        }
        if ($template->getID() > 0) {
            $input[Ticket::getTemplateFormFieldName()] = $template->getID();
        }
        // O GLPI só cobra um campo obrigatório se ele vier preenchido ou vazio, nunca ausente.
        foreach (array_diff_key($template->mandatory, $template->hidden, $input) as $field => $option) {
            if ($field !== '_documents_id') {
                $input[$field] = '';
            }
        }
        // Os padrões do GLPI trazem listas de arquivos vazias, que valeriam como "enviado".
        unset($input['_filename'], $input['_tag_filename'], $input['_content'], $input['_tag_content'], $input['_documents_id']);
        foreach ((array) ($predefined['_documents_id'] ?? []) as $document) {
            $input['_documents_id'][] = $document;
        }
        $input = array_replace($input, $files);

        if (self::plain((string) $input['name']) === '' && self::plain((string) $input['content']) === '') {
            throw new Refused('Escreva um título ou uma descrição.');
        }

        $ticket = new Ticket();
        if (!$ticket->can(-1, CREATE, $input)) {
            throw new Refused('Seu perfil não permite abrir chamados nesta entidade.');
        }
        $id = $ticket->add($input);
        if (!$id) {
            Messages::refuse('O GLPI não aceitou o chamado. Confira os campos.');
        }
        return (int) $id;
    }

    private static function template(int $entities_id, int $templates_id, int $type, int $categories_id): TicketTemplate
    {
        if ($templates_id > 0 && !isset(self::templates($entities_id)[$templates_id])) {
            throw new Refused('Este modelo não está disponível nesta entidade.');
        }
        $template = (new Ticket())->getITILTemplateToUse($templates_id, $type, $categories_id, $entities_id);
        if ($template->getID() > 0) {
            $template->getFromDBWithData($template->getID(), true);
        }
        return $template;
    }

    /** @return array<string, mixed> */
    private static function predefined(TicketTemplate $template): array
    {
        $values = $template->predefined;
        foreach (self::RELATIVE_DATES as $field) {
            if (!empty($values[$field])) {
                $values[$field] = Html::computeGenericDateTimeSearch($values[$field], false);
            }
        }
        return $values;
    }

    private static function plain(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', Text::fromHtml($html)));
    }

    /** @param class-string<\CommonDBTM> $class */
    private static function checkedDropdown(string $class, int $id, int $entities_id): int
    {
        if ($id <= 0) {
            return 0;
        }
        $found = countElementsInTable($class::getTable(), [
            'id' => $id,
            getEntitiesRestrictCriteria($class::getTable(), '', $entities_id, true),
        ]);
        if ($found === 0) {
            throw new Refused(sprintf('%s não disponível nesta entidade.', $class::getTypeName(1)));
        }
        return $id;
    }

    private static function checkedUser(int $id): int
    {
        $user = new User();
        if ($id > 0 && (!$user->getFromDB($id) || !$user->fields['is_active'] || $user->fields['is_deleted'])) {
            throw new Refused('Requerente não encontrado.');
        }
        return max(0, $id);
    }

    /**
     * @param mixed[] $values "Tipo:id"
     * @return array<string, int[]>
     */
    private static function checkedEquipment(array $values): array
    {
        $items = [];
        foreach ($values as $value) {
            [$itemtype, $id] = array_pad(explode(':', is_string($value) ? $value : '', 2), 2, '');
            $item = Equipment::load($itemtype, (int) $id);
            if ($item === null) {
                throw new Refused('Equipamento não encontrado.');
            }
            $items[$item::class][(int) $item->getID()] = (int) $item->getID();
        }
        return $items;
    }
}
