/* Técnico Móvel: painel de gestão. Sem dependências.
   O servidor manda os números já filtrados e com as permissões do GLPI; aqui só se desenha. */
(() => {
    'use strict';

    const base = document.body.dataset.base;
    const $ = (selector, root = document) => root.querySelector(selector);
    const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
    const el = (tag, { dataset, ...props } = {}, ...children) => {
        const node = Object.assign(document.createElement(tag), props);
        if (dataset) Object.assign(node.dataset, dataset);
        node.append(...children.filter((child) => child !== null && child !== undefined && child !== false && child !== ''));
        return node;
    };
    const SVG = 'http://www.w3.org/2000/svg';
    const svg = (tag, attrs = {}, ...children) => {
        const node = document.createElementNS(SVG, tag);
        for (const [name, value] of Object.entries(attrs)) node.setAttribute(name, value);
        node.append(...children);
        return node;
    };
    const icon = (name) => {
        const source = $(`#icones [data-icon="${name}"] svg`);
        return source ? source.cloneNode(true) : document.createTextNode('');
    };

    const number = new Intl.NumberFormat('pt-BR');
    const decimal = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 });
    const fmt = (value) => number.format(value);
    const plural = (count, one, many) => `${fmt(count)} ${count === 1 ? one : many}`;
    const pct = (value) => `${decimal.format(value)}%`;
    const hours = (seconds) => `${decimal.format(seconds / 3600)} h`;
    /** Mesmo formato do servidor (Dashboard::span). */
    function span(seconds) {
        const minutes = Math.floor(Math.max(0, seconds) / 60);
        const hrs = Math.floor(minutes / 60);
        const days = Math.floor(hrs / 24);
        if (minutes < 60) return `${minutes} min`;
        if (hrs < 10) return `${hrs} h${minutes % 60 ? ` ${String(minutes % 60).padStart(2, '0')} min` : ''}`;
        if (hrs < 24) return `${hrs} h`;
        if (days < 10) return `${days} d${hrs % 24 ? ` ${hrs % 24} h` : ''}`;
        return `${fmt(days)} d`;
    }
    const tidy = (name) => String(name).replaceAll(' > ', ' › ');

    const LISTS = {
        atrasados: { label: 'Atrasados', count: (k) => k.late, empty: 'Nenhum chamado atrasado. Tudo dentro do prazo.' },
        abertos: { label: 'Em aberto', count: (k) => k.open, empty: 'Nenhum chamado em aberto com estes filtros.' },
        realizados: { label: 'Realizados', count: (k) => k.done.value, empty: 'Nenhum chamado solucionado no período.' },
        tarefas: { label: 'Tarefas atrasadas', count: (k) => k.late_tasks, empty: 'Nenhuma tarefa planejada passou do horário.' },
    };
    const NOTES = {
        atrasados: 'Em aberto com o prazo de solução vencido, do mais atrasado para o menos.',
        abertos: 'Todos os chamados em aberto agora, do mais antigo para o mais novo.',
        realizados: 'Solucionados ou fechados no período, do mais recente. O relatório é o mesmo PDF que o técnico gera no app.',
        tarefas: 'Tarefas planejadas no GLPI que passaram do horário sem ser marcadas como feitas.',
    };

    let data = JSON.parse($('#dados').textContent);
    let breakdown = 'teams';

    /* ---------- Avisos e janelas ---------- */
    const toast = $('#aviso');
    let toastTimer;
    function notify(message) {
        ($('dialog[open]') || document.body).append(toast);
        toast.textContent = message;
        toast.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { toast.hidden = true; }, 5000);
    }

    $$('[data-open]').forEach((button) => button.addEventListener('click', () => {
        const dialog = $(`#${button.dataset.open}`);
        if (dialog.id === 'exportar') prepareExport();
        dialog.showModal();
    }));
    $$('dialog').forEach((dialog) => {
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog || event.target.closest('[data-close]')) dialog.close();
        });
    });
    $$('[data-theme-choice]').forEach((radio) => {
        radio.checked = radio.value === window.tecnicomovelTheme.choice;
        radio.addEventListener('change', () => { window.tecnicomovelTheme.choice = radio.value; });
    });
    $('[data-print]').addEventListener('click', () => window.print());
    let screenTheme;
    addEventListener('beforeprint', () => {
        screenTheme = document.documentElement.dataset.theme;
        document.documentElement.dataset.theme = 'light';
    });
    addEventListener('afterprint', () => { document.documentElement.dataset.theme = screenTheme; });

    /* ---------- Dica (tooltip) ---------- */
    const tip = $('#dica');
    function showTip(target, rows, point) {
        tip.replaceChildren(...rows);
        tip.hidden = false;
        const box = point || target.getBoundingClientRect();
        const x = point ? point.x : box.left + box.width / 2;
        const y = point ? point.y : box.top;
        const width = tip.offsetWidth;
        const height = tip.offsetHeight;
        const left = Math.min(Math.max(8, x - width / 2), innerWidth - width - 8);
        const top = y - height - 12 < 8 ? y + 18 : y - height - 12;
        tip.style.left = `${left + scrollX}px`;
        tip.style.top = `${top + scrollY}px`;
    }
    const hideTip = () => { tip.hidden = true; };
    /** Linha da dica: o número em destaque, o nome depois, com a marca da série. */
    const tipRow = (value, label, key = '') => el('div', { className: 'tip-row' },
        key ? el('span', { className: `tip-key ${key}` }) : null,
        el('strong', { textContent: value }),
        el('span', { textContent: label }));
    /** Liga a dica ao passar o mouse e ao focar pelo teclado. */
    function hoverable(node, rows) {
        node.addEventListener('pointerenter', () => showTip(node, rows()));
        node.addEventListener('pointerleave', hideTip);
        node.addEventListener('focus', () => showTip(node, rows()));
        node.addEventListener('blur', hideTip);
    }

    /* ---------- Filtros ---------- */
    const form = $('#filtros');
    const field = (name) => form.elements[name];
    const DEFAULTS = { equipe: 0, tecnico: 0, categoria: 0, prioridade: 0, busca: '' };

    function query(filters, extra = {}) {
        const params = new URLSearchParams();
        for (const [name, value] of Object.entries({ ...filters, ...extra })) {
            if (value !== '' && value !== 0 && value !== null && value !== undefined) params.set(name, value);
        }
        return params;
    }

    function readForm() {
        return {
            ...data.filters,
            de: field('de').value || data.filters.de,
            ate: field('ate').value || data.filters.ate,
            equipe: Number(field('equipe').value),
            tecnico: Number(field('tecnico').value),
            categoria: Number(field('categoria').value),
            prioridade: Number(field('prioridade').value),
            busca: field('busca').value.trim(),
        };
    }

    function fillSelect(select, all, options, value) {
        const current = String(value);
        const items = [{ id: 0, text: all }, ...options];
        if (!items.some((item) => String(item.id) === current)) items.push({ id: value, text: `#${value}` });
        select.replaceChildren(...items.map((item) => el('option', { value: item.id, textContent: tidy(item.text) })));
        select.value = current;
        select.closest('.filter').classList.toggle('active', current !== '0');
    }

    /* Datas no fuso do servidor: o dia de "hoje" vem dele. */
    const toDate = (ymd) => new Date(`${ymd}T12:00:00`);
    const ymd = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    const addDays = (day, days) => { const date = toDate(day); date.setDate(date.getDate() + days); return ymd(date); };
    function presetRange(preset) {
        const today = data.period.today;
        const date = toDate(today);
        if (preset === 'mes') return [ymd(new Date(date.getFullYear(), date.getMonth(), 1, 12)), today];
        if (preset === 'anterior') {
            return [ymd(new Date(date.getFullYear(), date.getMonth() - 1, 1, 12)), ymd(new Date(date.getFullYear(), date.getMonth(), 0, 12))];
        }
        return [addDays(today, 1 - Number(preset)), today];
    }

    function renderFilters() {
        const { filters, options } = data;
        field('de').value = filters.de;
        field('ate').value = filters.ate;
        field('de').max = data.period.today;
        field('ate').max = data.period.today;
        fillSelect(field('equipe'), data.scope.all ? 'Todas as equipes' : 'Todas as minhas equipes', options.teams, filters.equipe);
        fillSelect(field('tecnico'), 'Todos os técnicos', options.techs, filters.tecnico);
        fillSelect(field('categoria'), 'Todas as categorias', options.categories, filters.categoria);
        fillSelect(field('prioridade'), 'Todas', options.priorities, filters.prioridade);
        if (document.activeElement !== field('busca')) field('busca').value = filters.busca;
        field('busca').closest('.filter').classList.toggle('active', filters.busca !== '');

        $$('[data-preset]').forEach((button) => {
            const [from, until] = presetRange(button.dataset.preset);
            button.setAttribute('aria-pressed', String(from === filters.de && until === filters.ate));
        });
        const [from, until] = presetRange('30');
        const changed = Object.entries(DEFAULTS).some(([name, value]) => filters[name] !== value)
            || filters.de !== from || filters.ate !== until;
        $('[data-clear]').hidden = !changed;
    }

    form.addEventListener('submit', (event) => { event.preventDefault(); apply(readForm()); });
    form.addEventListener('change', (event) => {
        if (event.target.name === 'busca' || event.target.type === 'radio') return;
        if (event.target.type === 'date' && !event.target.value) return;
        apply(readForm());
    });
    let searchTimer;
    field('busca').addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => apply(readForm()), 450);
    });
    $$('[data-preset]').forEach((button) => button.addEventListener('click', () => {
        const [de, ate] = presetRange(button.dataset.preset);
        apply({ ...readForm(), de, ate });
    }));
    $('[data-clear]').addEventListener('click', () => {
        const [de, ate] = presetRange('30');
        field('busca').value = '';
        apply({ ...data.filters, ...DEFAULTS, de, ate });
    });

    /* ---------- Rede ---------- */
    let pending;
    async function get(path, params) {
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        document.body.classList.add('loading');
        try {
            const response = await fetch(`${base}/${path}?${params}`, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal,
            });
            if (response.status === 401) throw new Error('Sua sessão terminou. Entre de novo no GLPI e recarregue esta página.');
            if (response.status === 403) throw new Error('Seu perfil não tem acesso a este painel.');
            if (!response.ok) throw new Error(`O GLPI não respondeu (erro ${response.status}). Tente de novo.`);
            return await response.json();
        } catch (error) {
            if (error.name === 'AbortError') return undefined;
            notify(error instanceof TypeError ? 'Sem conexão com o GLPI. Tente de novo.' : error.message);
            return null;
        } finally {
            if (pending === controller) document.body.classList.remove('loading');
        }
    }

    function remember() {
        history.replaceState(null, '', `${location.pathname}?${query(data.filters)}`);
    }

    async function apply(filters) {
        if (filters.de > filters.ate) [filters.de, filters.ate] = [filters.ate, filters.de];
        const body = await get('gestao/dados', query(filters));
        if (body === undefined) return;
        if (!body) {
            renderFilters();
            return;
        }
        data = body;
        remember();
        renderAll();
    }

    async function showList(key) {
        const filters = { ...data.filters, lista: key };
        const body = await get('gestao/lista', query(filters));
        if (!body) return;
        data.filters = filters;
        data.list = body;
        remember();
        renderTabs();
        renderList();
    }

    $('#mais button').addEventListener('click', async () => {
        const list = data.list;
        const body = await get('gestao/lista', query(data.filters, { inicio: list.next }));
        if (!body) return;
        data.list = { ...body, rows: [...list.rows, ...body.rows], start: 0 };
        renderList(list.rows.length);
    });

    /* ---------- Cabeçalho ---------- */
    function renderStatus() {
        const { kpis, period, scope, filters, options } = data;
        const status = $('#situacao');
        const named = (list, id) => tidy(list.find((option) => option.id === id)?.text || `#${id}`);
        let teams = scope.all ? 'todas as equipes' : (scope.teams.length === 1 ? `equipe ${tidy(scope.teams[0])}` : `${scope.teams.length} equipes`);
        if (filters.equipe) teams = filters.equipe === -1 ? 'sem equipe' : `equipe ${named(options.teams, filters.equipe)}`;
        if (filters.tecnico) teams += filters.tecnico === -1 ? ', sem técnico' : `, ${named(options.techs, filters.tecnico)}`;
        const late = kpis.late > 0 ? ` · ${plural(kpis.late, 'atrasado', 'atrasados')} agora` : ' · nada atrasado';
        $('[data-text]', status).textContent = `${period.label} · ${teams}${late}`;
        status.classList.toggle('late', kpis.late > 0);
    }

    /* ---------- Indicadores ---------- */
    /**
     * Variação contra o período anterior, do mesmo tamanho. `better`: 'up', 'down' ou '' (neutro).
     */
    function delta(metric, kind, better) {
        const { value, previous } = metric;
        if (value === null || previous === null || previous === undefined) return null;
        const diff = value - previous;
        let text;
        if (kind === 'pct') text = `${diff > 0 ? '+' : diff < 0 ? '−' : ''}${decimal.format(Math.abs(diff))} p.p.`;
        else if (kind === 'span') text = diff === 0 ? 'igual' : `${diff > 0 ? '+' : '−'}${span(Math.abs(diff))}`;
        else if (kind === 'hours') text = `${diff > 0 ? '+' : diff < 0 ? '−' : ''}${hours(Math.abs(diff))}`;
        else if (previous === 0) text = diff === 0 ? 'igual' : `+${fmt(diff)}`;
        else text = `${diff > 0 ? '+' : diff < 0 ? '−' : ''}${decimal.format(Math.abs(diff) / previous * 100)}%`;

        const direction = diff > 0 ? 'up' : diff < 0 ? 'down' : 'flat';
        const tone = direction === 'flat' || !better ? 'neutral' : (direction === better ? 'good' : 'bad');
        const before = kind === 'pct' ? pct(previous) : kind === 'span' ? span(previous) : kind === 'hours' ? hours(previous) : fmt(previous);
        return el('span', {
            className: `kpi-delta ${tone}`,
            title: `Período anterior (${data.period.previous}): ${before}`,
        }, el('span', { className: 'arrow', textContent: direction === 'up' ? '↑' : direction === 'down' ? '↓' : '=', ariaHidden: 'true' }),
        `${text} `, el('span', { className: 'vs', textContent: 'vs. período anterior' }));
    }

    function tile({ label, value, sub, deltaNode, tone, list, iconName }) {
        const node = el(list ? 'button' : 'div', { className: `kpi${tone ? ` ${tone}` : ''}` },
            el('span', { className: 'kpi-label' }, iconName ? icon(iconName) : null, label),
            el('strong', { className: 'kpi-value', textContent: value }),
            deltaNode,
            sub ? el('span', { className: 'kpi-sub', textContent: sub }) : null);
        if (list) {
            node.type = 'button';
            node.title = `Ver a lista: ${LISTS[list].label}`;
            node.addEventListener('click', () => {
                $('#chamados').scrollIntoView({ behavior: 'smooth', block: 'start' });
                if (data.filters.lista !== list) showList(list);
            });
        }
        return node;
    }

    function renderKpis() {
        const k = data.kpis;
        const tiles = [
            tile({ label: 'Em aberto agora', value: fmt(k.open), sub: `${plural(k.waiting, 'pendente', 'pendentes')} · ${fmt(k.incoming)} sem técnico`, list: 'abertos' }),
            tile({
                label: 'Atrasados agora', value: fmt(k.late), list: 'atrasados',
                tone: k.late > 0 ? 'critical' : 'good', iconName: k.late > 0 ? 'alert' : 'check',
                sub: k.late_tasks ? `e ${plural(k.late_tasks, 'tarefa atrasada', 'tarefas atrasadas')}` : 'Prazo de solução vencido',
            }),
            tile({ label: 'Abertos no período', value: fmt(k.opened.value), deltaNode: delta(k.opened, 'count', '') }),
            tile({ label: 'Realizados no período', value: fmt(k.done.value), deltaNode: delta(k.done, 'count', 'up'), list: 'realizados' }),
            tile({
                label: 'Dentro do prazo', value: k.on_time.value === null ? '—' : pct(k.on_time.value), deltaNode: delta(k.on_time, 'pct', 'up'),
                sub: k.on_time.base ? `de ${plural(k.on_time.base, 'realizado com prazo', 'realizados com prazo')}` : 'Nenhum realizado tinha prazo',
            }),
            tile({
                label: 'Tempo médio de solução', value: k.resolution.value === null ? '—' : span(k.resolution.value),
                deltaNode: delta(k.resolution, 'span', 'down'), sub: 'Da abertura à solução',
            }),
            tile({ label: 'Horas registradas', value: hours(k.hours.value), deltaNode: delta(k.hours, 'hours', ''), sub: 'Nas tarefas do período' }),
        ];
        if (k.nonconform !== null) {
            tiles.push(tile({
                label: 'Com não conformidade', value: fmt(k.nonconform), tone: k.nonconform > 0 ? 'warning' : '',
                iconName: k.nonconform > 0 ? 'alert' : null, sub: 'Realizados com item fora do esperado no formulário',
            }));
        }
        $('#indicadores').replaceChildren(...tiles);
    }

    /* ---------- Abertos e realizados (linhas) ---------- */
    const FLOW = [
        { key: 'opened', label: 'Abertos', css: 's1' },
        { key: 'done', label: 'Realizados', css: 's2' },
    ];
    const UNITS = { day: 'Por dia', week: 'Por semana (começando na segunda)', month: 'Por mês' };
    const pointName = (point) => (data.series.unit === 'week' ? `Semana de ${point.label}` : point.label);

    function niceScale(max) {
        if (max <= 4) return { max: Math.max(1, max), step: 1 };
        const rough = max / 4;
        const magnitude = 10 ** Math.floor(Math.log10(rough));
        const step = [1, 2, 2.5, 5, 10].map((m) => m * magnitude).find((s) => s >= rough);
        return { max: Math.ceil(max / step) * step, step };
    }

    function renderFlow() {
        const box = $('#fluxo');
        const points = data.series.points;
        $('#fluxo-nota').textContent = `${UNITS[data.series.unit]}, ${data.period.label}.`;
        $('#fluxo-legenda').replaceChildren(...FLOW.map((s) => el('span', { className: 'legend-item' },
            el('span', { className: `legend-line ${s.css}` }), s.label)));

        const width = Math.max(300, box.clientWidth || 600);
        const height = 240;
        const pad = { top: 14, right: 96, bottom: 30, left: 40 };
        const plotW = width - pad.left - pad.right;
        const plotH = height - pad.top - pad.bottom;
        const scale = niceScale(Math.max(0, ...points.flatMap((p) => [p.opened, p.done])));
        const x = (i) => pad.left + (points.length === 1 ? plotW / 2 : (i * plotW) / (points.length - 1));
        const y = (v) => pad.top + plotH - (v / scale.max) * plotH;

        const chart = svg('svg', { viewBox: `0 0 ${width} ${height}`, width, height, class: 'flow', 'aria-hidden': 'true' });
        for (let tick = 0; tick <= scale.max; tick += scale.step) {
            chart.append(svg('line', { x1: pad.left, x2: pad.left + plotW, y1: y(tick), y2: y(tick), class: tick === 0 ? 'baseline' : 'grid' }));
            chart.append(svg('text', { x: pad.left - 8, y: y(tick) + 4, class: 'tick', 'text-anchor': 'end' }, document.createTextNode(fmt(tick))));
        }
        const every = Math.max(1, Math.ceil(points.length / Math.max(2, Math.floor(plotW / 64))));
        points.forEach((point, i) => {
            if (i % every === 0 || (i === points.length - 1 && (points.length - 1) % every > every / 2)) {
                chart.append(svg('text', { x: x(i), y: height - 8, class: 'tick', 'text-anchor': 'middle' }, document.createTextNode(point.label)));
            }
        });

        const last = points.length - 1;
        for (const s of FLOW) {
            const d = points.map((p, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)},${y(p[s.key]).toFixed(1)}`).join('');
            if (points.length > 1) chart.append(svg('path', { d, class: `line ${s.css}` }));
            chart.append(svg('circle', { cx: x(last), cy: y(points[last][s.key]), r: 4, class: `dot ${s.css}` }));
        }
        // Rótulo no fim de cada linha, só se não encostarem um no outro.
        const ends = FLOW.map((s) => ({ s, y: y(points[last][s.key]), value: points[last][s.key] }));
        if (Math.abs(ends[0].y - ends[1].y) >= 16) {
            for (const end of ends) {
                chart.append(svg('text', { x: x(last) + 10, y: end.y + 4, class: 'end-label' },
                    svg('tspan', { class: 'end-value' }, document.createTextNode(fmt(end.value))),
                    document.createTextNode(` ${end.s.label}`)));
            }
        }

        // Mira: uma linha vertical que vai para o ponto mais perto do cursor.
        const cross = svg('line', { y1: pad.top, y2: pad.top + plotH, class: 'crosshair', visibility: 'hidden' });
        const marks = FLOW.map((s) => svg('circle', { r: 5, class: `dot ${s.css}`, visibility: 'hidden' }));
        chart.append(cross, ...marks);

        const overlay = el('div', { className: 'chart-hit', tabIndex: 0, role: 'img' });
        overlay.setAttribute('aria-label', `Gráfico de linhas: abertos e realizados, ${UNITS[data.series.unit].toLowerCase()}. Use as setas para ler cada ponto; a tabela abaixo tem todos os valores.`);
        let index = last;
        const focusPoint = (i, pointer) => {
            index = Math.max(0, Math.min(last, i));
            const p = points[index];
            cross.setAttribute('x1', x(index));
            cross.setAttribute('x2', x(index));
            cross.setAttribute('visibility', 'visible');
            marks.forEach((mark, n) => {
                mark.setAttribute('cx', x(index));
                mark.setAttribute('cy', y(p[FLOW[n].key]));
                mark.setAttribute('visibility', 'visible');
            });
            const rect = box.getBoundingClientRect();
            showTip(overlay, [
                el('div', { className: 'tip-title', textContent: pointName(p) }),
                ...FLOW.map((s) => tipRow(fmt(p[s.key]), s.label, s.css)),
            ], { x: rect.left + (x(index) / width) * rect.width, y: rect.top + (pad.top / height) * rect.height + 4, ...pointer });
        };
        const leave = () => {
            cross.setAttribute('visibility', 'hidden');
            marks.forEach((mark) => mark.setAttribute('visibility', 'hidden'));
            hideTip();
        };
        overlay.addEventListener('pointermove', (event) => {
            const rect = box.getBoundingClientRect();
            const px = ((event.clientX - rect.left) / rect.width) * width;
            focusPoint(points.length === 1 ? 0 : Math.round(((px - pad.left) / plotW) * last));
        });
        overlay.addEventListener('pointerleave', leave);
        overlay.addEventListener('focus', () => focusPoint(index));
        overlay.addEventListener('blur', leave);
        overlay.addEventListener('keydown', (event) => {
            const moves = { ArrowLeft: -1, ArrowRight: 1, Home: -Infinity, End: Infinity };
            if (!(event.key in moves)) return;
            event.preventDefault();
            focusPoint(index + moves[event.key]);
        });

        box.replaceChildren(chart, overlay);
        $('#fluxo-tabela').replaceChildren(table(
            [data.series.unit === 'week' ? 'Semana de' : data.series.unit === 'month' ? 'Mês' : 'Dia', 'Abertos', 'Realizados'],
            points.map((p) => [p.label, fmt(p.opened), fmt(p.done)]),
        ));
    }

    /* ---------- Em aberto agora: situação (barra dividida) e idade (barras) ---------- */
    function renderBacklog() {
        const { status, age } = data.backlog;
        const total = status.reduce((sum, part) => sum + part.value, 0);
        const box = $('#situacoes');
        if (total === 0) {
            box.replaceChildren(el('p', { className: 'nothing', textContent: 'Nenhum chamado em aberto com estes filtros.' }));
        } else {
            const bar = el('div', { className: 'split', role: 'img' });
            bar.setAttribute('aria-label', status.map((p) => `${p.label}: ${fmt(p.value)}`).join(', '));
            const parts = status.filter((part) => part.value > 0).length;
            const width = (box.clientWidth || 400) - 2 * (parts - 1);
            status.forEach((part, n) => {
                if (part.value === 0) return;
                const share = part.value / total;
                const label = pct(Math.round(share * 1000) / 10);
                const block = el('span', { className: `part p${n + 1}`, tabIndex: 0 });
                block.style.width = `calc((100% - ${2 * (parts - 1)}px) * ${share})`;
                // O número só vai dentro do bloco quando cabe com folga.
                if (share * width >= label.length * 7.5 + 16) block.textContent = label;
                hoverable(block, () => [tipRow(fmt(part.value), `${part.label} (${label})`, `p${n + 1}`)]);
                bar.append(block);
            });
            const legend = el('div', { className: 'legend split-legend' }, ...status.map((part, n) => el('span', { className: 'legend-item' },
                el('span', { className: `legend-box p${n + 1}` }), part.label, el('b', { textContent: fmt(part.value) }))));
            box.replaceChildren(bar, legend);
        }

        const most = Math.max(1, ...age.map((band) => band.value));
        $('#idades').replaceChildren(el('ul', { className: 'bars' }, ...age.map((band, n) => {
            const bar = el('span', { className: `bar a${n + 1}`, tabIndex: 0 });
            bar.style.width = `${(band.value / most) * 100}%`;
            hoverable(bar, () => [tipRow(fmt(band.value), `${band.label}${total ? ` (${pct(Math.round((band.value / total) * 1000) / 10)})` : ''}`)]);
            return el('li', {},
                el('span', { className: 'bar-label', textContent: band.label }),
                el('span', { className: 'bar-track' }, bar, el('span', { className: 'bar-value', textContent: fmt(band.value) })));
        })));

        $('#fila-tabela').replaceChildren(
            table(['Situação', 'Chamados'], status.map((p) => [p.label, fmt(p.value)])),
            table(['Aberto há', 'Chamados'], age.map((b) => [b.label, fmt(b.value)])),
        );
    }

    function table(head, rows) {
        return el('table', { className: 'plain-table' },
            el('thead', {}, el('tr', {}, ...head.map((text) => el('th', { scope: 'col', textContent: text })))),
            el('tbody', {}, ...rows.map((row) => el('tr', {}, ...row.map((text) => el('td', { textContent: text }))))));
    }

    /* ---------- Por equipe / por técnico ---------- */
    $$('[data-breakdown]').forEach((button) => button.addEventListener('click', () => {
        breakdown = button.dataset.breakdown;
        renderBreakdown();
    }));

    function meter(value) {
        if (value === null) return el('span', { className: 'muted', textContent: 'sem prazo' });
        const tone = value >= 90 ? 'good' : value >= 70 ? 'warning' : 'critical';
        const fill = el('span', { className: 'meter-fill' });
        fill.style.width = `${value}%`;
        return el('span', { className: 'meter-cell' }, el('span', { className: `meter ${tone}` }, fill), el('span', { textContent: pct(value) }));
    }

    function renderBreakdown() {
        const teams = breakdown === 'teams';
        const rows = teams ? data.teams : data.techs;
        const filter = teams ? 'equipe' : 'tecnico';
        const selected = data.filters[filter];
        $$('[data-breakdown]').forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.breakdown === breakdown)));
        $('#resumo-titulo').textContent = teams ? 'Por equipe' : 'Por técnico';
        $('#resumo-nota').textContent = teams
            ? 'Equipe é o grupo atribuído ao chamado. Clique numa equipe para filtrar o painel por ela.'
            : 'Chamados pelo técnico atribuído; horas por quem fez a tarefa. Clique num técnico para filtrar.';

        if (rows.length === 0) {
            $('#resumo').replaceChildren(el('p', { className: 'nothing', textContent: 'Nenhum chamado com estes filtros.' }));
            return;
        }
        const busiest = Math.max(1, ...rows.map((row) => row.open));
        const head = [teams ? 'Equipe' : 'Técnico', 'Em aberto', 'Atrasados', 'Pendentes', 'Abertos no período', 'Realizados', 'Dentro do prazo', 'Tempo médio', 'Horas'];
        const body = rows.map((row) => {
            const id = row.id === 0 ? -1 : row.id;
            const active = selected === id;
            const pick = el('button', { type: 'button', className: 'link-button', textContent: tidy(row.name) });
            pick.title = active ? 'Tirar este filtro' : `Ver só ${teams ? 'esta equipe' : 'este técnico'}`;
            pick.addEventListener('click', () => apply({ ...data.filters, [filter]: active ? 0 : id }));
            const load = el('span', { className: 'load' });
            load.style.width = `${(row.open / busiest) * 100}%`;
            const tr = el('tr', { className: active ? 'selected' : '' },
                el('th', { scope: 'row', dataset: { label: head[0] } }, pick, active ? el('span', { className: 'badge', textContent: 'filtrado' }) : null),
                el('td', { className: 'num', dataset: { label: head[1] } }, el('span', { className: 'load-cell' }, el('span', { textContent: fmt(row.open) }), el('span', { className: 'load-track' }, load))),
                el('td', { className: 'num', dataset: { label: head[2] } }, row.late ? el('span', { className: 'badge danger' }, icon('clock'), fmt(row.late)) : el('span', { className: 'muted', textContent: '0' })),
                el('td', { className: 'num', dataset: { label: head[3] }, textContent: fmt(row.waiting) }),
                el('td', { className: 'num', dataset: { label: head[4] }, textContent: fmt(row.opened) }),
                el('td', { className: 'num', dataset: { label: head[5] }, textContent: fmt(row.done) }),
                el('td', { dataset: { label: head[6] } }, meter(row.on_time)),
                el('td', { className: 'num', dataset: { label: head[7] }, textContent: row.resolution === null ? '—' : span(row.resolution) }),
                el('td', { className: 'num', dataset: { label: head[8] }, textContent: row.hours ? hours(row.hours) : '—' }));
            tr.addEventListener('click', (event) => { if (!event.target.closest('button')) pick.click(); });
            return tr;
        });
        $('#resumo').replaceChildren(el('table', { className: 'data-table summary' },
            el('thead', {}, el('tr', {}, ...head.map((text, n) => el('th', { scope: 'col', className: n > 0 && n !== 6 ? 'num' : '', textContent: text })))),
            el('tbody', {}, ...body)));
    }

    /* ---------- Listas ---------- */
    function renderTabs() {
        const current = data.filters.lista;
        $('#abas').replaceChildren(...Object.entries(LISTS).map(([key, list]) => {
            const count = list.count(data.kpis);
            const tab = el('button', { type: 'button', role: 'tab', className: key === 'atrasados' || key === 'tarefas' ? 'risk' : '' },
                list.label, el('span', { className: 'count', textContent: count > 999 ? '999+' : fmt(count) }));
            tab.setAttribute('aria-selected', String(key === current));
            tab.tabIndex = key === current ? 0 : -1;
            tab.addEventListener('click', () => { if (key !== data.filters.lista) showList(key); });
            return tab;
        }));
        $('#lista-nota').textContent = NOTES[current];
    }
    $('#abas').addEventListener('keydown', (event) => {
        const tabs = $$('[role=tab]', event.currentTarget);
        const at = tabs.indexOf(document.activeElement);
        const step = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
        if (at < 0 || !step) return;
        const next = tabs[(at + step + tabs.length) % tabs.length];
        next.focus();
        next.click();
    });

    const link = (href, text, title) => el('a', { href, textContent: text, title });

    function actions(row, ticket) {
        const report = el('button', { type: 'button', className: 'action report', title: `Relatório do chamado ${ticket}` }, icon('report'), el('span', { textContent: 'Relatório' }));
        report.addEventListener('click', () => openReport(ticket, row.urls.report));
        return el('span', { className: 'actions-cell' },
            report,
            el('a', { className: 'action icon-only', href: row.urls.glpi, title: 'Abrir na tela completa do GLPI', ariaLabel: `Abrir o chamado ${ticket} no GLPI` }, icon('desktop')),
            el('a', { className: 'action icon-only', href: row.urls.app, title: 'Abrir no Técnico Móvel', ariaLabel: `Abrir o chamado ${ticket} no Técnico Móvel` }, icon('mobile')));
    }

    function ticketCell(row) {
        const meta = [row.category, row.location].filter(Boolean).map(tidy).join(' · ');
        return el('div', { className: 'ticket-cell' },
            el('span', { className: 'ticket-id', textContent: `#${row.id}` }),
            link(row.urls.glpi, row.name, 'Abrir no GLPI'),
            meta ? el('span', { className: 'muted', textContent: meta }) : null);
    }

    function peopleCell(row) {
        return el('div', { className: 'people-cell' },
            el('span', { textContent: row.teams.length ? row.teams.map(tidy).join(', ') : 'Sem equipe', className: row.teams.length ? '' : 'muted' }),
            el('span', { className: 'muted', textContent: row.techs.length ? row.techs.join(', ') : 'Sem técnico' }));
    }

    function statusCell(row) {
        return el('span', { className: `chips status-${row.status_key}` },
            el('span', { className: 'status', textContent: row.status }),
            row.priority >= 4 ? el('span', { className: `badge ${row.priority >= 5 ? 'danger' : 'high'}` }, icon('up'), row.priority_name) : null);
    }

    function formCell(row) {
        const f = row.form;
        if (!f) return el('span', { className: 'muted', textContent: '—' });
        return el('span', { className: 'chips' },
            el('span', { className: `badge ${f.pending ? 'form' : f.answered === f.total ? 'ok' : ''}` }, icon('form'), `${f.answered}/${f.total}`),
            f.nonconform ? el('span', { className: 'badge danger' }, icon('alert'), f.nonconform === 1 ? '1 não conforme' : `${f.nonconform} não conformes`) : null);
    }

    function onTimeCell(row) {
        if (row.on_time === null) return el('span', { className: 'muted', textContent: 'Sem prazo' });
        return row.on_time
            ? el('span', { className: 'badge ok' }, icon('check'), 'No prazo')
            : el('span', { className: 'badge danger' }, icon('clock'), 'Fora do prazo');
    }

    const COLUMNS = {
        atrasados: [
            ['Chamado', ticketCell], ['Equipe e técnico', peopleCell],
            ['Prazo', (r) => el('span', { textContent: r.due })],
            ['Atraso', (r) => el('span', { className: 'badge danger' }, icon('clock'), r.overdue)],
            ['Situação', statusCell], ['', (r) => actions(r, r.id)],
        ],
        abertos: [
            ['Chamado', ticketCell], ['Equipe e técnico', peopleCell],
            ['Aberto', (r) => el('span', { textContent: r.opened_ago, title: r.opened })],
            ['Prazo', (r) => (r.overdue ? el('span', { className: 'badge danger', title: `Venceu em ${r.due}` }, icon('clock'), `há ${r.overdue}`) : el('span', { textContent: r.due || '—', className: r.due ? '' : 'muted' }))],
            ['Situação', statusCell], ['', (r) => actions(r, r.id)],
        ],
        realizados: [
            ['Chamado', ticketCell], ['Equipe e técnico', peopleCell],
            ['Solucionado', (r) => el('span', { textContent: r.solved })],
            ['Tempo', (r) => el('span', { textContent: r.duration })],
            ['Prazo', onTimeCell], ['Formulário', formCell], ['', (r) => actions(r, r.id)],
        ],
        tarefas: [
            ['Tarefa', (r) => el('div', { className: 'ticket-cell' },
                el('strong', { textContent: r.period }),
                r.text ? el('span', { className: 'task-text', textContent: r.text }) : el('span', { className: 'muted' }, r.private ? icon('lock') : null, r.private ? 'Tarefa privada' : 'Sem descrição'))],
            ['Chamado', (r) => el('div', { className: 'ticket-cell' }, el('span', { className: 'ticket-id', textContent: `#${r.ticket}` }), link(r.urls.glpi, r.name, 'Abrir no GLPI'))],
            ['Responsável', (r) => el('span', { textContent: r.tech || 'Sem técnico', className: r.tech ? '' : 'muted' })],
            ['Atraso', (r) => el('span', { className: 'badge danger' }, icon('clock'), r.overdue)],
            ['', (r) => actions(r, r.ticket)],
        ],
    };

    function renderList(keep = 0) {
        const list = data.list;
        const columns = COLUMNS[list.key];
        const box = $('#lista');
        $('#mais').hidden = list.next === null;
        $('#mais button').textContent = list.next === null ? '' : `Carregar mais (${fmt(list.total - list.rows.length)} restantes)`;

        if (list.rows.length === 0) {
            box.replaceChildren(el('div', { className: 'empty-list' }, icon(list.key === 'atrasados' || list.key === 'tarefas' ? 'check' : 'search'),
                el('strong', { textContent: LISTS[list.key].empty })));
            return;
        }
        const rows = list.rows.map((row) => el('tr', {}, ...columns.map(([label, cell]) => el('td', { dataset: { label } }, cell(row)))));
        const existing = keep ? $('tbody', box) : null;
        if (existing) {
            existing.append(...rows.slice(keep));
            return;
        }
        box.replaceChildren(el('table', { className: `data-table list-${list.key}` },
            el('thead', {}, el('tr', {}, ...columns.map(([label]) => el('th', { scope: 'col', textContent: label })))),
            el('tbody', {}, ...rows)));
    }

    /* ---------- Relatório em PDF ---------- */
    const viewer = $('#relatorio');
    function openReport(ticket, url) {
        $('#relatorio-titulo').textContent = `Relatório do chamado #${ticket}`;
        $('[data-report-tab]', viewer).href = url;
        $('[data-frame]', viewer).src = url;
        viewer.showModal();
    }
    viewer.addEventListener('close', () => { $('[data-frame]', viewer).src = 'about:blank'; });

    /* ---------- Planilhas ---------- */
    function prepareExport() {
        const key = data.filters.lista;
        $$('[data-export]').forEach((anchor) => {
            const kind = anchor.dataset.export === 'lista' ? key : anchor.dataset.export;
            anchor.href = `${base}/gestao/exportar?${query(data.filters, { tipo: kind })}`;
        });
        $('[data-export="lista"] [data-label]').textContent = `Lista “${LISTS[key].label}” (${fmt(data.list.total)})`;
    }

    /* ---------- Tudo ---------- */
    function renderAll() {
        renderStatus();
        renderFilters();
        renderKpis();
        renderFlow();
        renderBacklog();
        renderBreakdown();
        renderTabs();
        renderList();
    }

    renderAll();
    let width = $('#fluxo').clientWidth;
    new ResizeObserver(() => {
        const now = $('#fluxo').clientWidth;
        if (Math.abs(now - width) < 8) return;
        width = now;
        renderFlow();
        renderBacklog();
    }).observe($('#fluxo'));
})();
