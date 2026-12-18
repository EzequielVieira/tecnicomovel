<?php

namespace GlpiPlugin\Tecnicomovel;

use CommonITILActor;
use DateTimeImmutable;
use Dropdown;
use Glpi\DBAL\QuerySubQuery;
use Group_User;
use ITILCategory;
use Planning;
use Session;
use Ticket;
use TicketTask;

/**
 * Painel do gestor: chamados por equipe, o que foi realizado no período, o que está
 * atrasado e os relatórios de atendimento.
 *
 * Equipe é o grupo atribuído ao chamado no GLPI; um chamado com dois grupos conta nos dois.
 * Atrasado é o chamado em aberto com o prazo de solução (SLA ou data informada) vencido.
 *
 * Quem entra:
 * - perfil com "Ver todos os chamados": todas as equipes das entidades ativas;
 * - responsável de grupo (Administração > Grupos > Usuários, coluna Responsável) com
 *   "Ver os chamados atribuídos (+ grupo)": só as equipes que gerencia, que são chamados
 *   que o GLPI já lhe mostra.
 */
final class Dashboard
{
    public const PAGE_SIZE    = 25;
    public const EXPORT_LIMIT = 10000;
    private const MAX_DAYS    = 366;

    public const LISTS = [
        'atrasados'  => 'Atrasados',
        'abertos'    => 'Em aberto',
        'realizados' => 'Realizados',
        'tarefas'    => 'Tarefas atrasadas',
    ];

    /** Planilhas que vão além das listas. */
    public const SUMMARIES = [
        'equipes'  => 'Equipes',
        'tecnicos' => 'Técnicos',
    ];

    /** "Sem equipe" e "Sem técnico" nos filtros. */
    public const NONE = -1;

    private const TICKETS = 'glpi_tickets';
    private const GROUPS  = 'glpi_groups_tickets';
    private const USERS   = 'glpi_tickets_users';
    private const FIELDS  = ['id', 'name', 'status', 'priority', 'date', 'solvedate', 'time_to_resolve', 'locations_id', 'itilcategories_id'];

    private const BACKLOG = [
        Ticket::INCOMING => 'Novo',
        Ticket::ASSIGNED => 'Em atendimento',
        Ticket::PLANNED  => 'Planejado',
        Ticket::WAITING  => 'Pendente',
    ];

    /** Idade dos chamados em aberto: até quantos dias, e o rótulo. */
    private const AGES = [
        [2, 'Até 2 dias'],
        [7, '3 a 7 dias'],
        [30, '8 a 30 dias'],
        [PHP_INT_MAX, 'Mais de 30 dias'],
    ];

    private const MONTHS = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];

    /** @var int[]|null equipes que o usuário pode ver; null para todas */
    private ?array $scope;
    private string $now;
    /** @var array<string, string> nomes já buscados nesta resposta */
    private array $names = [];

    /** @param array{de: string, ate: string, equipe: int, tecnico: int, categoria: int, prioridade: int, busca: string, lista: string} $filters */
    public function __construct(private array $filters)
    {
        $this->scope = self::managedGroups();
        $this->now   = (string) $_SESSION['glpi_currenttime'];

        // Quem vê só as próprias equipes não escolhe outra, nem "sem equipe".
        if ($this->scope !== null && !in_array($this->filters['equipe'], $this->scope, true)) {
            $this->filters['equipe'] = 0;
        }
    }

    /**
     * Equipes que o usuário acompanha no painel.
     *
     * @return int[]|null null: todas; vazio: nenhuma, e o painel não abre
     */
    public static function managedGroups(): ?array
    {
        global $DB;

        if (Session::haveRight(Ticket::$rightname, Ticket::READALL)) {
            return null;
        }
        // O GLPI mostra a quem tem este direito os chamados atribuídos aos grupos dele.
        $mine = array_map('intval', $_SESSION['glpigroups'] ?? []);
        if (!Session::haveRight(Ticket::$rightname, Ticket::READASSIGN) || $mine === []) {
            return [];
        }
        $rows = $DB->request([
            'SELECT' => 'groups_id',
            'FROM'   => Group_User::getTable(),
            'WHERE'  => [
                'users_id'   => (int) Session::getLoginUserID(),
                'is_manager' => 1,
                'groups_id'  => $mine,
            ],
        ]);
        $groups = [];
        foreach ($rows as $row) {
            $groups[] = (int) $row['groups_id'];
        }
        return array_values(array_unique($groups));
    }

    public static function canView(): bool
    {
        return Session::getCurrentInterface() === 'central'
            && Ticket::canView()
            && self::managedGroups() !== [];
    }

    /**
     * Filtros da tela, lidos do endereço. Sem período, valem os últimos 30 dias.
     *
     * @param array<string, string> $query
     * @return array{de: string, ate: string, equipe: int, tecnico: int, categoria: int, prioridade: int, busca: string, lista: string}
     */
    public static function filters(array $query): array
    {
        $today = substr((string) $_SESSION['glpi_currenttime'], 0, 10);
        $until = self::day($query['ate'] ?? '') ?? $today;
        $from  = self::day($query['de'] ?? '') ?? self::shift($until, -29);
        if ($from > $until) {
            [$from, $until] = [$until, $from];
        }
        $from = max($from, self::shift($until, 1 - self::MAX_DAYS));
        $list = $query['lista'] ?? '';

        return [
            'de'         => $from,
            'ate'        => $until,
            'equipe'     => max(self::NONE, (int) ($query['equipe'] ?? 0)),
            'tecnico'    => max(self::NONE, (int) ($query['tecnico'] ?? 0)),
            'categoria'  => max(0, (int) ($query['categoria'] ?? 0)),
            'prioridade' => max(0, min(6, (int) ($query['prioridade'] ?? 0))),
            'busca'      => mb_substr(trim($query['busca'] ?? ''), 0, 100),
            'lista'      => isset(self::LISTS[$list]) ? $list : 'atrasados',
        ];
    }

    /** @return array<string, mixed> tudo o que a tela mostra ao abrir ou ao mudar um filtro */
    public function all(): array
    {
        return $this->panorama() + ['list' => $this->list($this->filters['lista'], 0)];
    }

    /** @return array<string, mixed> */
    public function panorama(): array
    {
        $from  = $this->filters['de'];
        $until = $this->filters['ate'];
        $days  = self::days($from, $until);
        $prev_until = self::shift($from, -1);
        $prev_from  = self::shift($from, -$days);

        $open       = $this->fetch($this->openNow());
        $done       = $this->fetch($this->solvedBetween($from, $until));
        $opened     = $this->fetch($this->openedBetween($from, $until));
        $work       = $this->work($from, $until);
        $late_tasks = $this->lateTasks();
        $prev_done  = $this->fetch($this->solvedBetween($prev_from, $prev_until));
        $prev_work  = $this->work($prev_from, $prev_until);

        $ids = array_merge(array_keys($open), array_keys($done), array_keys($opened), array_column($work, 'tickets_id'));
        [$groups, $users] = self::actors($ids);
        $forms = TemplateFormsBridge::available()
            ? count(TemplateFormsBridge::nonConformByTicket(array_keys($done)))
            : null;

        $late = array_filter($open, $this->isLate(...));
        $by_status = static fn(int $status): int => count(array_filter($open, static fn(array $t): bool => (int) $t['status'] === $status));

        // Horas por equipe vão para as equipes do chamado; por técnico, para quem fez a tarefa.
        $team_work = [];
        $tech_work = [];
        $tech_ids  = [];
        foreach ($work as $task) {
            foreach ($groups[$task['tickets_id']] ?? [0] as $group) {
                $team_work[$group] = ($team_work[$group] ?? 0) + $task['seconds'];
            }
            $tech_work[$task['users_id']] = ($tech_work[$task['users_id']] ?? 0) + $task['seconds'];
            $tech_ids[] = $task['users_id'];
        }
        foreach ($users as $assigned) {
            array_push($tech_ids, ...$assigned);
        }

        $teams = $this->breakdown($open, $done, $opened, $groups, $team_work, $this->onlyTeams());
        foreach ($teams as &$row) {
            $row['name'] = $row['id'] === 0 ? 'Sem equipe' : $this->name('glpi_groups', $row['id']);
        }
        unset($row);
        $techs = $this->breakdown($open, $done, $opened, $users, $tech_work, $this->onlyTechs());
        foreach ($techs as &$row) {
            $row['name'] = $row['id'] === 0 ? 'Sem técnico' : $this->userName($row['id']);
        }
        unset($row);

        return [
            'filters' => $this->filters,
            'period'  => [
                'from'     => $from,
                'until'    => $until,
                'days'     => $days,
                'label'    => date('d/m/Y', strtotime($from)) . ' a ' . date('d/m/Y', strtotime($until)),
                'previous' => date('d/m/Y', strtotime($prev_from)) . ' a ' . date('d/m/Y', strtotime($prev_until)),
                'today'    => substr($this->now, 0, 10),
            ],
            'scope'   => [
                'all'   => $this->scope === null,
                'teams' => $this->scope === null ? [] : array_map(fn(int $id): string => $this->name('glpi_groups', $id), $this->scope),
            ],
            'options' => $this->options($tech_ids),
            'kpis'    => [
                'open'       => count($open),
                'late'       => count($late),
                'waiting'    => $by_status(Ticket::WAITING),
                'incoming'   => $by_status(Ticket::INCOMING),
                'late_tasks' => count($late_tasks),
                'opened'     => ['value' => count($opened), 'previous' => count($this->fetch($this->openedBetween($prev_from, $prev_until)))],
                'done'       => ['value' => count($done), 'previous' => count($prev_done)],
                'on_time'    => ['value' => self::onTimeRate($done), 'previous' => self::onTimeRate($prev_done), 'base' => count(array_filter($done, self::hasDue(...)))],
                'resolution' => ['value' => self::averageResolution($done), 'previous' => self::averageResolution($prev_done)],
                'hours'      => ['value' => array_sum(array_column($work, 'seconds')), 'previous' => array_sum(array_column($prev_work, 'seconds'))],
                'nonconform' => $forms,
            ],
            'series'  => $this->series($opened, $done),
            'backlog' => $this->backlog($open),
            'teams'   => $teams,
            'techs'   => $techs,
        ];
    }

    /**
     * Uma página de uma das listas.
     *
     * @return array{key: string, rows: array<int, array<string, mixed>>, total: int, start: int, next: int|null}
     */
    public function list(string $key, int $start, int $size = self::PAGE_SIZE): array
    {
        $key   = isset(self::LISTS[$key]) ? $key : 'atrasados';
        $items = $this->collect($key);
        $page  = array_slice($items, $start, $size, true);
        $next  = $start + $size;

        return [
            'key'   => $key,
            'rows'  => $key === 'tarefas' ? $this->taskRows($page) : $this->ticketRows($page, true),
            'total' => count($items),
            'start' => $start,
            'next'  => $next < count($items) ? $next : null,
        ];
    }

    /** Planilha (CSV com ponto e vírgula e BOM, como o Excel em português abre). */
    public function csv(string $what): string
    {
        $lines = match ($what) {
            'equipes', 'tecnicos' => $this->summaryLines($what),
            'tarefas'             => $this->taskLines(),
            default               => $this->ticketLines($what),
        };

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($lines as $line) {
            // Texto que começa com = + - @ viraria fórmula na planilha.
            $line = array_map(static fn(mixed $cell): mixed => is_string($cell) && preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'" . $cell : $cell, $line);
            fputcsv($out, $line, ';', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    /* ---------- Consultas ---------- */

    /**
     * Critérios comuns: entidades ativas, equipes do gestor e filtros da tela.
     *
     * @param bool $by_technician falso nas tarefas, que filtram pelo técnico da própria tarefa
     * @return array<int|string, mixed>
     */
    private function where(bool $by_technician = true): array
    {
        $filters = $this->filters;
        $where   = [self::TICKETS . '.is_deleted' => 0] + getEntitiesRestrictCriteria(self::TICKETS);

        if ($this->scope !== null) {
            $where[] = [self::TICKETS . '.id' => self::assigned(self::GROUPS, 'groups_id', $this->scope)];
        }
        if ($filters['equipe'] > 0) {
            $where[] = [self::TICKETS . '.id' => self::assigned(self::GROUPS, 'groups_id', [$filters['equipe']])];
        } elseif ($filters['equipe'] === self::NONE) {
            $where[] = ['NOT' => [self::TICKETS . '.id' => self::assigned(self::GROUPS, 'groups_id')]];
        }
        if ($by_technician && $filters['tecnico'] > 0) {
            $where[] = [self::TICKETS . '.id' => self::assigned(self::USERS, 'users_id', [$filters['tecnico']])];
        } elseif ($by_technician && $filters['tecnico'] === self::NONE) {
            $where[] = ['NOT' => [self::TICKETS . '.id' => self::assigned(self::USERS, 'users_id')]];
        }
        if ($filters['categoria'] > 0) {
            // A categoria leva junto as subcategorias.
            $where[self::TICKETS . '.itilcategories_id'] = array_values(array_map('intval', getSonsOf(ITILCategory::getTable(), $filters['categoria'])));
        }
        if ($filters['prioridade'] > 0) {
            $where[self::TICKETS . '.priority'] = $filters['prioridade'];
        }
        if ($filters['busca'] !== '') {
            $any    = [self::TICKETS . '.name' => ['LIKE', '%' . addcslashes($filters['busca'], '%_\\') . '%']];
            $number = ltrim($filters['busca'], '#');
            if ($number !== '' && ctype_digit($number)) {
                $any[self::TICKETS . '.id'] = (int) $number;
            }
            $where[] = ['OR' => $any];
        }
        return $where;
    }

    /** @param int[]|null $ids null: qualquer um */
    private static function assigned(string $table, string $field, ?array $ids = null): QuerySubQuery
    {
        $where = ['type' => CommonITILActor::ASSIGN];
        if ($ids !== null) {
            $where[$field] = $ids;
        }
        return new QuerySubQuery(['SELECT' => 'tickets_id', 'FROM' => $table, 'WHERE' => $where]);
    }

    /**
     * @param array<int, array<int|string, mixed>> $conditions somadas aos critérios comuns
     * @param string[]                             $order
     * @return array<int, array<string, mixed>> chamados por id, na ordem pedida
     */
    private function fetch(array $conditions, array $order = [self::TICKETS . '.id ASC']): array
    {
        global $DB;

        $where = $this->where();
        foreach ($conditions as $condition) {
            $where[] = $condition;
        }
        $tickets = [];
        $rows    = $DB->request([
            'SELECT' => array_map(static fn(string $field): string => self::TICKETS . '.' . $field, self::FIELDS),
            'FROM'   => self::TICKETS,
            'WHERE'  => $where,
            'ORDER'  => $order,
        ]);
        foreach ($rows as $row) {
            $tickets[(int) $row['id']] = $row;
        }
        return $tickets;
    }

    /** @return array<int, array<int|string, mixed>> */
    private function openNow(): array
    {
        return [[self::TICKETS . '.status' => Ticket::getNotSolvedStatusArray()]];
    }

    /** @return array<int, array<int|string, mixed>> */
    private function lateNow(): array
    {
        return [...$this->openNow(), [self::TICKETS . '.time_to_resolve' => ['<', $this->now]]];
    }

    /** @return array<int, array<int|string, mixed>> */
    private function solvedBetween(string $from, string $until): array
    {
        return [
            [self::TICKETS . '.status' => [Ticket::SOLVED, Ticket::CLOSED]],
            [self::TICKETS . '.solvedate' => ['>=', "$from 00:00:00"]],
            [self::TICKETS . '.solvedate' => ['<', self::shift($until, 1) . ' 00:00:00']],
        ];
    }

    /** @return array<int, array<int|string, mixed>> */
    private function openedBetween(string $from, string $until): array
    {
        return [
            [self::TICKETS . '.date' => ['>=', "$from 00:00:00"]],
            [self::TICKETS . '.date' => ['<', self::shift($until, 1) . ' 00:00:00']],
        ];
    }

    /** Filtro de técnico aplicado à tarefa (quem fez), e não ao chamado. */
    private function taskTechnician(string $tasks): array
    {
        return match (true) {
            $this->filters['tecnico'] > 0           => ["$tasks.users_id_tech" => $this->filters['tecnico']],
            $this->filters['tecnico'] === self::NONE => ["$tasks.users_id_tech" => 0],
            default                                  => [],
        };
    }

    /**
     * Tempo registrado nas tarefas do período, pela data da tarefa.
     *
     * @return array<int, array{tickets_id: int, users_id: int, seconds: int}>
     */
    private function work(string $from, string $until): array
    {
        global $DB;

        $tasks   = TicketTask::getTable();
        $where   = $this->where(false) + $this->taskTechnician($tasks);
        $where[] = ["$tasks.date" => ['>=', "$from 00:00:00"]];
        $where[] = ["$tasks.date" => ['<', self::shift($until, 1) . ' 00:00:00']];
        $where[] = ["$tasks.actiontime" => ['>', 0]];

        $rows = $DB->request([
            'SELECT'     => ["$tasks.tickets_id", "$tasks.users_id_tech", "$tasks.users_id", "$tasks.actiontime"],
            'FROM'       => $tasks,
            'INNER JOIN' => [self::TICKETS => ['ON' => [self::TICKETS => 'id', $tasks => 'tickets_id']]],
            'WHERE'      => $where,
        ]);
        $work = [];
        foreach ($rows as $row) {
            $work[] = [
                'tickets_id' => (int) $row['tickets_id'],
                'users_id'   => (int) ($row['users_id_tech'] ?: $row['users_id']),
                'seconds'    => (int) $row['actiontime'],
            ];
        }
        return $work;
    }

    /**
     * Tarefas planejadas que passaram do horário sem ser feitas, em chamados em aberto.
     *
     * @return array<int, array<string, mixed>>
     */
    private function lateTasks(): array
    {
        global $DB;

        $tasks   = TicketTask::getTable();
        $where   = $this->where(false) + $this->taskTechnician($tasks);
        $where[] = ["$tasks.state" => Planning::TODO];
        $where[] = ["$tasks.end" => ['<', $this->now]];
        $where[] = [self::TICKETS . '.status' => Ticket::getNotSolvedStatusArray()];

        $rows = $DB->request([
            'SELECT'     => [
                "$tasks.id", "$tasks.tickets_id", "$tasks.users_id_tech", "$tasks.users_id", "$tasks.content",
                "$tasks.is_private", "$tasks.begin", "$tasks.end", self::TICKETS . '.name AS ticket_name',
            ],
            'FROM'       => $tasks,
            'INNER JOIN' => [self::TICKETS => ['ON' => [self::TICKETS => 'id', $tasks => 'tickets_id']]],
            'WHERE'      => $where,
            'ORDER'      => ["$tasks.end ASC", "$tasks.id ASC"],
        ]);
        return iterator_to_array($rows, false);
    }

    /**
     * Equipes e técnicos atribuídos a cada chamado.
     *
     * @param int[] $ids
     * @return array{0: array<int, int[]>, 1: array<int, int[]>}
     */
    private static function actors(array $ids): array
    {
        global $DB;

        $groups = [];
        $users  = [];
        foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
            $rows = $DB->request([
                'SELECT' => ['tickets_id', 'groups_id'],
                'FROM'   => self::GROUPS,
                'WHERE'  => ['tickets_id' => $chunk, 'type' => CommonITILActor::ASSIGN],
            ]);
            foreach ($rows as $row) {
                $groups[(int) $row['tickets_id']][] = (int) $row['groups_id'];
            }
            $rows = $DB->request([
                'SELECT' => ['tickets_id', 'users_id'],
                'FROM'   => self::USERS,
                'WHERE'  => ['tickets_id' => $chunk, 'type' => CommonITILActor::ASSIGN, 'users_id' => ['>', 0]],
            ]);
            foreach ($rows as $row) {
                $users[(int) $row['tickets_id']][] = (int) $row['users_id'];
            }
        }
        return [$groups, $users];
    }

    /* ---------- Contas ---------- */

    /** @param array<string, mixed> $ticket */
    private function isLate(array $ticket): bool
    {
        return self::hasDue($ticket)
            && in_array((int) $ticket['status'], Ticket::getNotSolvedStatusArray(), true)
            && $ticket['time_to_resolve'] < $this->now;
    }

    /** @param array<string, mixed> $ticket */
    private static function hasDue(array $ticket): bool
    {
        return !empty($ticket['time_to_resolve']);
    }

    /** @param array<string, mixed> $ticket solucionado */
    private static function onTime(array $ticket): bool
    {
        return (string) $ticket['solvedate'] <= (string) $ticket['time_to_resolve'];
    }

    /** @param array<string, mixed> $ticket solucionado */
    private static function resolution(array $ticket): int
    {
        return max(0, (int) strtotime((string) $ticket['solvedate']) - (int) strtotime((string) $ticket['date']));
    }

    /**
     * Percentual dos realizados que tinham prazo e terminaram dentro dele.
     *
     * @param array<int, array<string, mixed>> $done
     */
    private static function onTimeRate(array $done): ?float
    {
        $due = array_filter($done, self::hasDue(...));
        return $due === [] ? null : round(100 * count(array_filter($due, self::onTime(...))) / count($due), 1);
    }

    /**
     * Tempo médio entre a abertura e a solução, em segundos corridos.
     *
     * @param array<int, array<string, mixed>> $done
     */
    private static function averageResolution(array $done): ?int
    {
        return $done === [] ? null : intdiv(array_sum(array_map(self::resolution(...), $done)), count($done));
    }

    /**
     * Abertos e realizados por dia, semana ou mês, conforme o tamanho do período.
     *
     * @param array<int, array<string, mixed>> $opened
     * @param array<int, array<string, mixed>> $done
     * @return array{unit: string, points: array<int, array{label: string, from: string, opened: int, done: int}>}
     */
    private function series(array $opened, array $done): array
    {
        $from  = $this->filters['de'];
        $until = $this->filters['ate'];
        $days  = self::days($from, $until);
        $unit  = $days <= 62 ? 'day' : ($days <= 190 ? 'week' : 'month');

        $points = [];
        for ($day = $from; $day <= $until; $day = self::shift($day, 1)) {
            $key = self::bucket($day, $unit);
            $points[$key] ??= ['label' => self::bucketLabel($key, $unit), 'from' => $key, 'opened' => 0, 'done' => 0];
        }
        foreach ($opened as $ticket) {
            $key = self::bucket(substr((string) $ticket['date'], 0, 10), $unit);
            if (isset($points[$key])) {
                $points[$key]['opened']++;
            }
        }
        foreach ($done as $ticket) {
            $key = self::bucket(substr((string) $ticket['solvedate'], 0, 10), $unit);
            if (isset($points[$key])) {
                $points[$key]['done']++;
            }
        }
        return ['unit' => $unit, 'points' => array_values($points)];
    }

    private static function bucket(string $day, string $unit): string
    {
        return match ($unit) {
            'week'  => self::shift($day, 1 - (int) date('N', (int) strtotime($day))),
            'month' => substr($day, 0, 7) . '-01',
            default => $day,
        };
    }

    private static function bucketLabel(string $key, string $unit): string
    {
        $time = (int) strtotime($key);
        return $unit === 'month'
            ? self::MONTHS[(int) date('n', $time) - 1] . '/' . date('y', $time)
            : date('d/m', $time);
    }

    /**
     * Chamados em aberto por situação e por idade.
     *
     * @param array<int, array<string, mixed>> $open
     * @return array{status: array<int, array{key: string, label: string, value: int}>, age: array<int, array{label: string, value: int}>}
     */
    private function backlog(array $open): array
    {
        $status = [];
        foreach (self::BACKLOG as $code => $label) {
            $status[] = [
                'key'   => Ticket::getStatusKey($code),
                'label' => $label,
                'value' => count(array_filter($open, static fn(array $t): bool => (int) $t['status'] === $code)),
            ];
        }

        $age   = array_map(static fn(array $band): array => ['label' => $band[1], 'value' => 0], self::AGES);
        $today = (int) strtotime(substr($this->now, 0, 10));
        foreach ($open as $ticket) {
            $days = intdiv(max(0, $today - (int) strtotime(substr((string) $ticket['date'], 0, 10))), DAY_TIMESTAMP);
            foreach (self::AGES as $index => $band) {
                if ($days <= $band[0]) {
                    $age[$index]['value']++;
                    break;
                }
            }
        }
        return ['status' => $status, 'age' => $age];
    }

    /**
     * Uma linha por equipe (ou por técnico) com os mesmos números do panorama.
     *
     * @param array<int, array<string, mixed>> $open
     * @param array<int, array<string, mixed>> $done
     * @param array<int, array<string, mixed>> $opened
     * @param array<int, int[]>                $owners chamado => equipes (ou técnicos); 0 = nenhum
     * @param array<int, int>                  $work   equipe (ou técnico) => segundos
     * @param int[]|null                       $only   só estas linhas
     * @return array<int, array<string, mixed>>
     */
    private function breakdown(array $open, array $done, array $opened, array $owners, array $work, ?array $only): array
    {
        $blank = ['open' => 0, 'late' => 0, 'waiting' => 0, 'opened' => 0, 'done' => 0, 'due' => 0, 'on_time' => 0, 'resolution' => 0, 'hours' => 0];
        $rows  = [];
        $each  = static function (array $tickets, callable $count) use ($owners, $only, $blank, &$rows): void {
            foreach ($tickets as $id => $ticket) {
                foreach (array_unique($owners[$id] ?? [0]) as $owner) {
                    if ($only === null || in_array($owner, $only, true)) {
                        $rows[$owner] ??= $blank;
                        $count($rows[$owner], $ticket);
                    }
                }
            }
        };

        $each($open, function (array &$row, array $ticket): void {
            $row['open']++;
            $row['late']    += (int) $this->isLate($ticket);
            $row['waiting'] += (int) ((int) $ticket['status'] === Ticket::WAITING);
        });
        $each($opened, static function (array &$row): void {
            $row['opened']++;
        });
        $each($done, static function (array &$row, array $ticket): void {
            $row['done']++;
            $row['resolution'] += self::resolution($ticket);
            if (self::hasDue($ticket)) {
                $row['due']++;
                $row['on_time'] += (int) self::onTime($ticket);
            }
        });
        foreach ($work as $owner => $seconds) {
            if ($only === null || in_array($owner, $only, true)) {
                $rows[$owner] ??= $blank;
                $rows[$owner]['hours'] += $seconds;
            }
        }

        $result = [];
        foreach ($rows as $owner => $row) {
            $result[] = [
                'id'         => (int) $owner,
                'open'       => $row['open'],
                'late'       => $row['late'],
                'waiting'    => $row['waiting'],
                'opened'     => $row['opened'],
                'done'       => $row['done'],
                'on_time'    => $row['due'] > 0 ? round(100 * $row['on_time'] / $row['due'], 1) : null,
                'resolution' => $row['done'] > 0 ? intdiv($row['resolution'], $row['done']) : null,
                'hours'      => $row['hours'],
            ];
        }
        // Primeiro quem tem mais atrasados; depois a maior fila.
        usort($result, static fn(array $a, array $b): int => [$b['late'], $b['open'], $b['done']] <=> [$a['late'], $a['open'], $a['done']]);
        return $result;
    }

    /** @return int[]|null linhas da tabela de equipes */
    private function onlyTeams(): ?array
    {
        return match (true) {
            $this->filters['equipe'] > 0            => [$this->filters['equipe']],
            $this->filters['equipe'] === self::NONE => [0],
            default                                 => $this->scope,
        };
    }

    /** @return int[]|null linhas da tabela de técnicos */
    private function onlyTechs(): ?array
    {
        return match (true) {
            $this->filters['tecnico'] > 0            => [$this->filters['tecnico']],
            $this->filters['tecnico'] === self::NONE => [0],
            default                                  => null,
        };
    }

    /* ---------- Listas ---------- */

    /** @return array<int, array<string, mixed>> tudo o que a lista tem, na ordem da tela */
    private function collect(string $key): array
    {
        return match ($key) {
            'abertos'    => $this->fetch($this->openNow(), [self::TICKETS . '.date ASC']),
            'realizados' => $this->fetch($this->solvedBetween($this->filters['de'], $this->filters['ate']), [self::TICKETS . '.solvedate DESC']),
            'tarefas'    => $this->lateTasks(),
            default      => $this->fetch($this->lateNow(), [self::TICKETS . '.time_to_resolve ASC']),
        };
    }

    /**
     * @param array<int, array<string, mixed>> $tickets por id
     * @param bool                             $detailed inclui a situação do formulário (uma consulta por chamado)
     * @return array<int, array<string, mixed>>
     */
    private function ticketRows(array $tickets, bool $detailed): array
    {
        [$groups, $users] = self::actors(array_keys($tickets));
        $nonconform = $detailed ? [] : TemplateFormsBridge::nonConformByTicket(array_keys($tickets));

        $rows = [];
        foreach ($tickets as $id => $ticket) {
            $status = (int) $ticket['status'];
            $solved = in_array($status, [Ticket::SOLVED, Ticket::CLOSED], true) && !empty($ticket['solvedate']);
            $due    = (string) ($ticket['time_to_resolve'] ?? '');
            $form   = $detailed ? TemplateFormsBridge::status((int) $id) : null;
            $name   = trim((string) $ticket['name']);

            $rows[] = [
                'id'            => (int) $id,
                'name'          => $name !== '' ? $name : 'Sem título',
                'status'        => TicketList::statusName($status),
                'status_key'    => Ticket::getStatusKey($status),
                'priority'      => (int) $ticket['priority'],
                'priority_name' => Ticket::getPriorityName((int) $ticket['priority']),
                'teams'         => array_map(fn(int $group): string => $this->name('glpi_groups', $group), $groups[$id] ?? []),
                'techs'         => array_map(fn(int $user): string => $this->userName($user), $users[$id] ?? []),
                'category'      => $this->name('glpi_itilcategories', (int) $ticket['itilcategories_id']),
                'location'      => $this->name('glpi_locations', (int) $ticket['locations_id']),
                'opened'        => Text::dateTime($ticket['date']),
                'opened_ago'    => Text::ago($ticket['date']),
                'due'           => Text::dateTime($due !== '' ? $due : null),
                'overdue'       => $this->isLate($ticket) ? self::span((int) strtotime($this->now) - (int) strtotime($due)) : '',
                'solved'        => $solved ? Text::dateTime($ticket['solvedate']) : '',
                'on_time'       => $solved && $due !== '' ? self::onTime($ticket) : null,
                'duration'      => $solved ? self::span(self::resolution($ticket)) : '',
                'form'          => $form === null ? null : [
                    'answered'   => $form['answered'],
                    'total'      => $form['total'],
                    'pending'    => $solved ? 0 : count($form['pending']),
                    'nonconform' => count($form['nonconform']),
                ],
                'nonconform'    => $detailed ? count($form['nonconform'] ?? []) : ($nonconform[$id] ?? 0),
                'urls'          => self::urls((int) $id),
            ];
        }
        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $tasks
     * @return array<int, array<string, mixed>>
     */
    private function taskRows(array $tasks): array
    {
        $see_private = Session::haveRight(TicketTask::$rightname, TicketTask::SEEPRIVATE);
        $me          = (int) Session::getLoginUserID();

        $rows = [];
        foreach ($tasks as $task) {
            $tickets_id = (int) $task['tickets_id'];
            // Tarefa privada: o texto só para quem já poderia lê-lo no GLPI.
            $hidden = $task['is_private'] && !$see_private && (int) $task['users_id'] !== $me && (int) $task['users_id_tech'] !== $me;
            $name   = trim((string) $task['ticket_name']);
            $text   = $hidden ? '' : Text::fromHtml((string) $task['content']);

            $rows[] = [
                'id'      => (int) $task['id'],
                'ticket'  => $tickets_id,
                'name'    => $name !== '' ? $name : 'Sem título',
                'text'    => mb_strlen($text) > 180 ? mb_substr($text, 0, 179) . '…' : $text,
                'private' => (bool) $task['is_private'],
                'tech'    => (int) $task['users_id_tech'] > 0 ? $this->userName((int) $task['users_id_tech']) : '',
                'period'  => Text::period($task['begin'], $task['end']),
                'overdue' => self::span((int) strtotime($this->now) - (int) strtotime((string) $task['end'])),
                'urls'    => ['app' => Url::ticket($tickets_id) . '#tarefa-' . (int) $task['id']] + self::urls($tickets_id),
            ];
        }
        return $rows;
    }

    /** @return array{app: string, glpi: string, report: string} */
    private static function urls(int $tickets_id): array
    {
        return [
            'app'    => Url::ticket($tickets_id),
            'glpi'   => Ticket::getFormURLWithID($tickets_id),
            'report' => Url::ticket($tickets_id) . '/relatorio',
        ];
    }

    /* ---------- Planilhas ---------- */

    /** @return array<int, array<int, mixed>> */
    private function ticketLines(string $key): array
    {
        $lines = [[
            'Chamado', 'Título', 'Situação', 'Prioridade', 'Equipe', 'Técnico', 'Categoria', 'Local',
            'Aberto em', 'Prazo de solução', 'Atraso', 'Solucionado em', 'Dentro do prazo', 'Tempo de solução', 'Itens não conformes',
        ]];
        $tickets = array_slice($this->collect($key), 0, self::EXPORT_LIMIT, true);
        foreach ($this->ticketRows($tickets, false) as $row) {
            $lines[] = [
                $row['id'], $row['name'], $row['status'], $row['priority_name'], implode(', ', $row['teams']), implode(', ', $row['techs']),
                $row['category'], $row['location'], $row['opened'], $row['due'], $row['overdue'], $row['solved'],
                $row['on_time'] === null ? '' : ($row['on_time'] ? 'Sim' : 'Não'), $row['duration'], $row['nonconform'] ?: '',
            ];
        }
        return $lines;
    }

    /** @return array<int, array<int, mixed>> */
    private function taskLines(): array
    {
        $lines = [['Chamado', 'Título do chamado', 'Tarefa', 'Responsável', 'Planejada para', 'Atraso']];
        foreach ($this->taskRows(array_slice($this->lateTasks(), 0, self::EXPORT_LIMIT)) as $row) {
            $lines[] = [$row['ticket'], $row['name'], $row['text'], $row['tech'], $row['period'], $row['overdue']];
        }
        return $lines;
    }

    /** @return array<int, array<int, mixed>> */
    private function summaryLines(string $what): array
    {
        $panorama = $this->panorama();
        $lines    = [[
            $what === 'equipes' ? 'Equipe' : 'Técnico', 'Em aberto', 'Atrasados', 'Pendentes',
            'Abertos no período', 'Realizados no período', 'Dentro do prazo (%)', 'Tempo médio de solução', 'Horas registradas',
        ]];
        foreach ($panorama[$what === 'equipes' ? 'teams' : 'techs'] as $row) {
            $lines[] = [
                $row['name'], $row['open'], $row['late'], $row['waiting'], $row['opened'], $row['done'],
                $row['on_time'] === null ? '' : number_format($row['on_time'], 1, ',', ''),
                $row['resolution'] === null ? '' : self::span($row['resolution']),
                number_format($row['hours'] / HOUR_TIMESTAMP, 1, ',', ''),
            ];
        }
        $lines[] = [];
        $lines[] = ['Período', $panorama['period']['label']];
        return $lines;
    }

    /* ---------- Opções dos filtros e nomes ---------- */

    /**
     * @param int[] $tech_ids técnicos que aparecem nos chamados do panorama
     * @return array<string, array<int, array{id: int, text: string}>>
     */
    private function options(array $tech_ids): array
    {
        global $DB;

        $teams = [];
        if ($this->scope === null) {
            $rows = $DB->request([
                'SELECT' => ['id', 'completename'],
                'FROM'   => 'glpi_groups',
                'WHERE'  => ['is_assign' => 1] + getEntitiesRestrictCriteria('glpi_groups', '', '', true),
                'ORDER'  => 'completename',
            ]);
            foreach ($rows as $row) {
                $teams[] = ['id' => (int) $row['id'], 'text' => (string) $row['completename']];
            }
            $teams[] = ['id' => self::NONE, 'text' => 'Sem equipe'];
        } else {
            foreach ($this->scope as $id) {
                $teams[] = ['id' => $id, 'text' => $this->name('glpi_groups', $id)];
            }
            usort($teams, static fn(array $a, array $b): int => strcasecmp($a['text'], $b['text']));
        }

        if ($this->filters['tecnico'] > 0) {
            $tech_ids[] = $this->filters['tecnico'];
        }
        $techs = [];
        foreach (array_unique(array_filter($tech_ids)) as $id) {
            $techs[] = ['id' => (int) $id, 'text' => $this->userName((int) $id)];
        }
        usort($techs, static fn(array $a, array $b): int => strcasecmp($a['text'], $b['text']));
        $techs[] = ['id' => self::NONE, 'text' => 'Sem técnico'];

        $categories = [];
        $rows       = $DB->request([
            'SELECT' => ['id', 'completename'],
            'FROM'   => ITILCategory::getTable(),
            'WHERE'  => getEntitiesRestrictCriteria(ITILCategory::getTable(), '', '', true),
            'ORDER'  => 'completename',
        ]);
        foreach ($rows as $row) {
            $categories[] = ['id' => (int) $row['id'], 'text' => (string) $row['completename']];
        }

        $priorities = [];
        foreach (range(6, 1) as $priority) {
            $priorities[] = ['id' => $priority, 'text' => Ticket::getPriorityName($priority)];
        }

        return ['teams' => $teams, 'techs' => $techs, 'categories' => $categories, 'priorities' => $priorities];
    }

    private function name(string $table, int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        return $this->names["$table:$id"] ??= self::readable((string) Dropdown::getDropdownName($table, $id), $id);
    }

    private function userName(int $id): string
    {
        return $this->names["user:$id"] ??= self::readable((string) getUserName($id), $id);
    }

    /** Item apagado volta do GLPI como espaço em HTML. */
    private static function readable(string $name, int $id): string
    {
        $name = trim(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return $name !== '' ? $name : "#$id";
    }

    /* ---------- Datas ---------- */

    /** "45 min", "5 h 20 min", "2 d 4 h", "12 d" */
    public static function span(int $seconds): string
    {
        $minutes = intdiv(max(0, $seconds), MINUTE_TIMESTAMP);
        $hours   = intdiv($minutes, 60);
        $days    = intdiv($hours, 24);
        return match (true) {
            $minutes < 60 => $minutes . ' min',
            $hours < 10   => $hours . ' h' . ($minutes % 60 > 0 ? sprintf(' %02d min', $minutes % 60) : ''),
            $hours < 24   => $hours . ' h',
            $days < 10    => $days . ' d' . ($hours % 24 > 0 ? ' ' . ($hours % 24) . ' h' : ''),
            default       => $days . ' d',
        };
    }

    private static function day(string $value): ?string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    private static function shift(string $day, int $days): string
    {
        return date('Y-m-d', (int) strtotime(sprintf('%s %+d days', $day, $days)));
    }

    private static function days(string $from, string $until): int
    {
        return (int) round(((int) strtotime($until) - (int) strtotime($from)) / DAY_TIMESTAMP) + 1;
    }
}
