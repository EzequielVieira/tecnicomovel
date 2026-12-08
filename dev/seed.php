<?php

/**
 * Dados de TESTE para o ambiente de dev/docker-compose.yml. Só para um GLPI vazio.
 *
 * Uso: sh dev/reset.sh, que recria o ambiente e chama este arquivo.
 */

use Glpi\Kernel\Kernel;
use GlpiPlugin\Templateforms\Question;
use GlpiPlugin\Templateforms\TemplateForm;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
chdir('/var/www/glpi');
require 'vendor/autoload.php';
global $kernel, $DB, $CFG_GLPI;
$kernel = new Kernel('production');
$kernel->boot();

$auth = new Auth();
$auth->auth_succeded = true;
$auth->user = new User();
$auth->user->getFromDBbyName('glpi');
Session::init($auth);

if (countElementsInTable('glpi_tickets') > 0) {
    exit("Este GLPI já tem chamados; nada foi criado.\n");
}

$add = static function (string $class, array $input): int {
    $id = (new $class())->add($input);
    if (!$id) {
        throw new RuntimeException("Falhou: $class " . json_encode([$input, $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? []], JSON_UNESCAPED_UNICODE));
    }
    return (int) $id;
};
$user = static function (string $login): int {
    $user = new User();
    $user->getFromDBbyName($login);
    return (int) $user->getID();
};

Config::setConfigurationValues('core', ['language' => 'pt_BR', 'url_base' => $argv[1] ?? 'http://localhost:8095']);
$tech = $user('tech');
(new User())->update(['id' => $tech, 'firstname' => 'Carla', 'realname' => 'Souza']);
(new User())->update(['id' => $user('post-only'), 'firstname' => 'Bruno', 'realname' => 'Lima', 'phone' => '(31) 3333-0000']);

$profile = new Profile();
$profile->getFromDBByCrit(['name' => 'Read-Only']);
$add(User::class, [
    'name' => 'leitura', 'password' => 'leitura', 'password2' => 'leitura', 'firstname' => 'Lia', 'realname' => 'Leitora',
    '_profiles_id' => $profile->getID(), '_entities_id' => 0, '_is_recursive' => 1,
]);

$group    = $add(Group::class, ['name' => 'Campo', 'entities_id' => 0, 'is_recursive' => 1, 'is_assign' => 1, 'is_requester' => 1]);
$add(Group_User::class, ['groups_id' => $group, 'users_id' => $tech]);
$filial   = $add(Entity::class, ['name' => 'Filial Centro', 'entities_id' => 0]);
$bloco    = $add(Location::class, ['name' => 'Bloco A', 'entities_id' => 0, 'is_recursive' => 1, 'address' => "Avenida Afonso Pena, 1500\nCentro", 'town' => 'Belo Horizonte', 'state' => 'MG']);
$sala     = $add(Location::class, ['name' => 'Sala 12', 'locations_id' => $bloco, 'entities_id' => 0, 'is_recursive' => 1]);
$rede     = $add(ITILCategory::class, ['name' => 'Rede', 'entities_id' => 0, 'is_recursive' => 1, 'is_incident' => 1, 'is_request' => 1]);
$add(SolutionType::class, ['name' => 'Troca de peça', 'entities_id' => 0, 'is_recursive' => 1]);
$computer = $add(Computer::class, ['name' => 'Recepção 01', 'serial' => 'SN-4471', 'otherserial' => 'INV-0012', 'entities_id' => 0, 'locations_id' => $sala]);

// Modelo cobrado pela categoria: título, descrição e local obrigatórios.
$option = static fn(string $field): int => (int) array_search($field, TicketTemplate::getAllowedFields(true, true), true);
$strict = $add(TicketTemplate::class, ['name' => 'Infraestrutura', 'entities_id' => 0, 'is_recursive' => 1]);
foreach (['name', 'content', 'locations_id'] as $field) {
    $add(TicketTemplateMandatoryField::class, ['tickettemplates_id' => $strict, 'num' => $option($field)]);
}
$add(ITILCategory::class, ['name' => 'Infraestrutura', 'entities_id' => 0, 'is_recursive' => 1, 'is_incident' => 1, 'is_request' => 1, 'tickettemplates_id_incident' => $strict]);

$photo = $add(TicketTemplate::class, ['name' => 'Com foto', 'entities_id' => 0, 'is_recursive' => 1]);
$add(TicketTemplateMandatoryField::class, ['tickettemplates_id' => $photo, 'num' => $option('_documents_id')]);

$preventive = $add(TicketTemplate::class, ['name' => 'Manutenção preventiva', 'entities_id' => 0, 'is_recursive' => 1]);
foreach ([
    'name'              => 'Preventiva dos computadores',
    'content'           => '<p>Executar a rotina:</p><ul><li>Limpeza</li><li>Atualizações</li></ul>',
    'type'              => Ticket::DEMAND_TYPE,
    '_users_id_assign'  => $tech,
    'itilcategories_id' => $rede,
] as $field => $value) {
    $add(TicketTemplatePredefinedField::class, ['tickettemplates_id' => $preventive, 'num' => $option($field), 'value' => $value]);
}

if (Plugin::isPluginActive('templateforms')) {
    $add(TemplateForm::class, ['tickettemplates_id' => $preventive, 'is_active' => 1, 'is_blocking' => 1]);
    foreach ([
        ['Limpeza interna feita', 'checkbox', 1, ''],
        ['Temperatura medida (°C)', 'number', 1, ''],
        ['Estado geral', 'select', 1, "Bom\nRegular\nRuim"],
        ['Data da próxima visita', 'date', 0, ''],
        ['Observações', 'textarea', 0, ''],
    ] as $rank => [$name, $type, $mandatory, $options]) {
        $add(Question::class, ['tickettemplates_id' => $preventive, 'name' => $name, 'type' => $type, 'is_mandatory' => $mandatory, '_options_text' => $options, 'rank' => $rank + 1]);
    }
}

$add(Ticket::class, ['name' => 'Impressora não puxa papel', 'content' => '<p>Trava na bandeja 2 desde ontem.</p>', 'entities_id' => 0, 'locations_id' => $sala, '_users_id_requester' => $user('post-only'), 'urgency' => 4, 'impact' => 4, '_users_id_assign' => $tech, 'items_id' => ['Computer' => [$computer]]]);
$add(Ticket::class, ['name' => 'Sem internet na sala de reunião', 'content' => '<p>Cabo e wi-fi não funcionam.</p>', 'entities_id' => 0, '_users_id_requester' => $user('post-only'), '_users_id_assign' => 0, '_groups_id_assign' => $group]);
$add(Ticket::class, ['name' => 'Pedido de segundo monitor', 'content' => '<p>Para a mesa da recepção.</p>', 'entities_id' => $filial, 'type' => Ticket::DEMAND_TYPE, '_users_id_requester' => $user('post-only'), '_users_id_assign' => 0]);

// Agenda do técnico; a última tarefa é de outra pessoa e não pode aparecer para ele.
foreach ([
    [1, 'Trocar o rolete', 'today 08:00', 'today 09:30', $tech, Planning::TODO],
    [1, 'Conferir o estoque de peças', 'today 07:00', 'today 07:30', $tech, Planning::DONE],
    [1, 'Voltar para revisar', '+2 days 14:00', '+2 days 15:00', $tech, Planning::TODO],
    [1, 'Visita do mês que vem', '+30 days 14:00', '+30 days 15:00', $tech, Planning::TODO],
    [2, 'Testar o ponto de rede', '-1 day 10:00', '-1 day 11:00', $tech, Planning::TODO],
    [1, 'Tarefa de outra pessoa', 'today 10:00', 'today 11:00', $user('glpi'), Planning::TODO],
] as [$ticket, $content, $begin, $end, $who, $state]) {
    $add(TicketTask::class, [
        'tickets_id' => $ticket, 'content' => "<p>$content</p>", 'users_id_tech' => $who, 'state' => $state,
        'plan' => ['begin' => date('Y-m-d H:i:s', strtotime($begin)), 'end' => date('Y-m-d H:i:s', strtotime($end))],
    ]);
}

// Recorrência vencida: quem cria o chamado é a ação automática, como em produção.
$recurrent = $add(TicketRecurrent::class, ['name' => 'Preventiva semanal', 'entities_id' => 0, 'is_active' => 1, 'tickettemplates_id' => $preventive, 'begin_date' => date('Y-m-d H:i:s', time() - 8 * DAY_TIMESTAMP), 'periodicity' => WEEK_TIMESTAMP, 'create_before' => 0, 'end_date' => null, 'calendars_id' => 0]);
$DB->update('glpi_ticketrecurrents', ['next_creation_date' => date('Y-m-d H:i:s', time() - 60)], ['id' => $recurrent]);
$DB->update('glpi_crontasks', ['mode' => CronTask::MODE_EXTERNAL, 'state' => CronTask::STATE_WAITING, 'lastrun' => null], ['name' => 'RecurrentItems']);
echo "Pronto. Usuários: tech (técnico), leitura (somente leitura), post-only (autoatendimento); senha igual ao login (a do post-only é postonly).\n";
