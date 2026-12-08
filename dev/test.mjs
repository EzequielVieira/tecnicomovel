// Teste de ponta a ponta por HTTP contra o ambiente de dev/docker-compose.yml, logo após
// dev/seed.php e a criação do chamado recorrente (veja o README). Uso: node dev/test.mjs
import assert from 'node:assert/strict';

const ROOT = process.env.GLPI_URL || 'http://localhost:8095';
const APP = `${ROOT}/plugins/tecnicomovel`;
const RECURRENT = 4;

class Client {
    jar = new Map();

    async raw(url, options = {}) {
        const response = await fetch(url, {
            redirect: 'manual', ...options,
            headers: { Cookie: [...this.jar].map(([k, v]) => `${k}=${v}`).join('; '), ...options.headers },
        });
        for (const cookie of response.headers.getSetCookie()) {
            const [pair] = cookie.split(';');
            this.jar.set(pair.slice(0, pair.indexOf('=')), pair.slice(pair.indexOf('=') + 1));
        }
        return response;
    }

    static async login(name, redirect = '', password = name) {
        const client = new Client();
        const html = await (await client.raw(`${ROOT}/?redirect=${encodeURIComponent(redirect)}`)).text();
        const token = html.match(/name="_glpi_csrf_token" value="([^"]+)"/)[1];
        const field = (pattern) => html.match(pattern)[1];
        const body = new URLSearchParams({
            [field(/name="(login_name|fielda\w+)"/)]: name,
            [field(/name="(login_password|fieldb\w+)"/)]: password,
            _glpi_csrf_token: token, auth: 'local', redirect, submit: '',
        });
        const response = await client.raw(`${ROOT}/front/login.php`, { method: 'POST', body });
        client.landing = response.headers.get('location');
        assert.equal(response.status, 302, `login de ${name}`);
        return client;
    }

    get(path) { return this.raw(APP + path, { headers: { Accept: 'text/html' } }); }

    async json(path) {
        const response = await this.raw(APP + path, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        return { status: response.status, body: await response.json().catch(() => null) };
    }

    async post(path, fields = {}, { files = [], key = '', token } = {}) {
        token ??= (await this.json('/token')).body?.token ?? '';
        const body = new FormData();
        for (const [name, value] of Object.entries(fields)) body.append(name, value);
        for (const [name, content] of files) body.append('arquivos[]', new Blob([content]), name);
        const response = await this.raw(APP + path, {
            method: 'POST', body,
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': token, 'X-Envio-Id': key },
        });
        return { status: response.status, body: await response.json().catch(() => null) };
    }
}

let failures = 0;
async function test(name, run) {
    try {
        await run();
        console.log(`ok     ${name}`);
    } catch (error) {
        failures++;
        console.log(`FALHOU ${name}\n       ${String(error.message).split('\n').slice(0, 6).join('\n       ')}`);
    }
}
const page = async (client, path, status = 200) => {
    const response = await client.get(path);
    const text = await response.text();
    assert.equal(response.status, status, `${path}: ${text.slice(0, 300)}`);
    return text;
};
const count = (text, needle) => text.split(needle).length - 1;
const image = () => Buffer.concat([PNG, Buffer.from(String(Math.random()))]); // o GLPI reaproveita arquivos idênticos
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');

const anonymous = new Client();
const tech = await Client.login('tech', '/plugins/tecnicomovel/');
const reader = await Client.login('leitura');
const requester = await Client.login('post-only', '', 'postonly');

await test('sem login vai para a tela de entrada', async () => {
    const response = await anonymous.get('/chamado/1');
    assert.equal(response.status, 302);
    assert.match(response.headers.get('location'), /redirect=.*tecnicomovel/);
    assert.equal((await anonymous.json('/token')).status, 401);
});
await test('ícone da tela inicial: entra ou leva à lista', async () => {
    const out = await anonymous.get('/entrar');
    assert.equal(out.status, 302);
    assert.ok(out.headers.get('location').startsWith('/?redirect='), out.headers.get('location'));
    const inside = await tech.get('/entrar');
    assert.equal(inside.status, 302);
    assert.ok(inside.headers.get('location').endsWith('/plugins/tecnicomovel/'), inside.headers.get('location'));
});
await test('login volta para a interface móvel', () => assert.match(tech.landing, /tecnicomovel/));

await test('filas do técnico', async () => {
    const mine = await page(tech, '/');
    assert.match(mine, /Impressora não puxa papel/);
    assert.match(mine, /Preventiva dos computadores/);
    assert.match(mine, /Formulário: faltam 3/);
    assert.doesNotMatch(mine, /Sem internet na sala/);
    assert.match(await page(tech, '/?fila=grupo'), /Sem internet na sala/);
    assert.match(await page(tech, '/?fila=novos'), /Pedido de segundo monitor/);
    assert.equal(count(await page(tech, '/?fila=todos'), 'class="card '), 4);
});
await test('busca por número, título e requerente', async () => {
    assert.equal(count(await page(tech, '/?busca=3'), 'class="card '), 1);
    assert.equal(count(await page(tech, '/?busca=reuni%C3%A3o'), 'class="card '), 1);
    assert.equal(count(await page(tech, '/?busca=Bruno'), 'class="card '), 3);
    assert.equal(count(await page(tech, "/?busca=%27%22%3Cb%3E%25"), 'class="card '), 0);
});
await test('usuário sem grupo não vê chamados na fila do grupo', async () => {
    assert.equal(count(await page(reader, '/?fila=grupo'), 'class="card '), 0);
});

await test('agenda: atrasadas, hoje e próximos dias, só do técnico', async () => {
    const html = await page(tech, '/agenda');
    const order = ['Atrasadas', 'Testar o ponto de rede', 'Hoje', 'Conferir o estoque de peças', 'Trocar o rolete', 'Voltar para revisar'].map((text) => html.indexOf(text));
    assert.ok(order.every((position, i) => position > (order[i - 1] ?? 0)), order.join());
    assert.equal(count(html, 'class="visit-main"'), 4);
    assert.doesNotMatch(html, /Tarefa de outra pessoa|Visita do mês que vem/);
    assert.match(html, /08:00<\/strong><small>até 09:30/);
    const none = await page(reader, '/agenda');
    assert.match(none, /Nenhuma tarefa planejada para hoje/);
    assert.equal(count(none, 'class="visit-main"'), 0);
});
await test('como chegar usa o endereço do nível acima', async () => {
    const route = 'https://www.google.com/maps/dir/?api=1&amp;destination=Avenida+Afonso+Pena%2C+1500%2C+Centro%2C+Belo+Horizonte%2C+MG"';
    const html = await page(tech, '/chamado/1');
    assert.ok(html.includes(route), html.match(/google[^"]*/)?.[0]);
    assert.match(html, /\d, 08:00 às 09:30/);
    assert.equal(count(await page(tech, '/agenda'), route), 2, 'tarefas em aberto do chamado com endereço');
    assert.doesNotMatch(await page(tech, '/chamado/2'), /google/);
});

await test('abre chamado comum com foto e equipamento, sem duplicar no reenvio', async () => {
    const fields = { entities_id: 0, type: 1, template: 0, name: 'Teste <b>comum</b>', content: 'Linha 1\nLinha <script>2', urgency: 3, 'equipment[]': 'Computer:1', assign_me: 1 };
    const options = { files: [['foto.png', image()]], key: 'envio-teste-novo' };
    const first = await tech.post('/novo', fields, options);
    assert.equal(first.status, 200, JSON.stringify(first.body));
    const again = await tech.post('/novo', fields, options);
    assert.deepEqual(again.body, first.body);
    tech.ticket = Number(first.body.redirect.match(/\d+$/)[0]);
    const html = await page(tech, `/chamado/${tech.ticket}`);
    assert.match(html, /Teste &lt;b&gt;comum/);
    assert.doesNotMatch(html, /<script>2/);
    assert.match(html, /Recepção 01/);
    assert.match(html, /foto\.png/);
    assert.match(html, /Souza Carla/);
});
await test('modelo da categoria cobra campo obrigatório', async () => {
    const rules = await tech.json('/novo/campos?entidade=0&modelo=0&tipo=1&categoria=2');
    assert.ok(rules.body.mandatory.includes('locations_id'), JSON.stringify(rules.body));
    const refused = await tech.post('/novo', { entities_id: 0, type: 1, itilcategories_id: 2, name: 'Sem local', content: 'x' });
    assert.equal(refused.status, 422);
    assert.match(refused.body.message, /Localização/);
    const accepted = await tech.post('/novo', { entities_id: 0, type: 1, itilcategories_id: 2, name: 'Com local', content: 'x', locations_id: 2 });
    assert.equal(accepted.status, 200, JSON.stringify(accepted.body));
});
const templateId = async (name) => (await page(tech, '/novo')).match(new RegExp(`value="(\\d+)">${name}`))[1];
await test('modelo que exige documento', async () => {
    const fields = { entities_id: 0, type: 1, template: await templateId('Com foto'), name: 'Com foto', content: 'x' };
    assert.equal((await tech.post('/novo', fields)).status, 422);
    const sent = await tech.post('/novo', fields, { files: [['etiqueta.png', image()]] });
    assert.equal(sent.status, 200, JSON.stringify(sent.body));
});
await test('abre chamado a partir do modelo com formulário', async () => {
    const template = await templateId('Manutenção preventiva');
    const rules = (await tech.json(`/novo/campos?entidade=0&modelo=${template}&tipo=1&categoria=0`)).body;
    assert.equal(rules.values.name, 'Preventiva dos computadores');
    const result = await tech.post('/novo', { entities_id: 0, template, type: rules.values.type, itilcategories_id: 1, name: rules.values.name, content: rules.values.content, urgency: 3 });
    assert.equal(result.status, 200, JSON.stringify(result.body));
    const html = await page(tech, result.body.redirect.replace(/.*tecnicomovel/, ''));
    assert.match(html, /0 de 5 respondidas/);
    assert.match(html, /<li>Limpeza<\/li>/, 'formatação do modelo preservada');
});

for (const [label, id] of [['comum', () => tech.ticket], ['recorrente', () => RECURRENT]]) {
    await test(`chamado ${label}: acompanhamento, tarefa, anexo`, async () => {
        const url = `/chamado/${id()}`;
        assert.equal((await tech.post(`${url}/acompanhamento`, { content: '  ' })).status, 422);
        for (const [path, fields, files] of [
            ['acompanhamento', { content: 'Cheguei ao local' }, [['a.png', image()]]],
            ['acompanhamento', { content: 'Nota interna', private: 1 }, []],
            ['tarefa', { content: 'Troquei o cabo', hours: 1, minutes: 20, done: 1 }, []],
            ['tarefa', { content: 'Voltar com a peça', hours: 0, minutes: 0 }, []],
            ['anexo', {}, [['b.txt', `conteúdo ${label}`]]],
        ]) {
            const result = await tech.post(`${url}/${path}`, fields, { files });
            assert.equal(result.status, 200, `${path}: ${JSON.stringify(result.body)}`);
        }
        const html = await page(tech, url);
        for (const text of ['Cheguei ao local', 'Nota interna', 'Privado', '1 h 20 min', 'a.png', 'b.txt']) assert.ok(html.includes(text), text);
        const todo = html.slice(html.indexOf('Voltar com a peça')).match(/tarefa\/(\d+)\/estado/)[1];
        assert.equal((await tech.post(`${url}/tarefa/${todo}/estado`, { done: 1 })).status, 200);
        assert.equal((await tech.post(`/chamado/3/tarefa/${todo}/estado`, { done: 1 })).status, 404);
    });
}

await test('arquivo proibido é recusado', async () => {
    const result = await tech.post(`/chamado/${tech.ticket}/anexo`, {}, { files: [['x.php', '<?php']] });
    assert.equal(result.status, 422);
});

await test('formulário obrigatório bloqueia e depois libera a solução', async () => {
    const url = `/chamado/${RECURRENT}`;
    const blocked = await tech.post(`${url}/solucao`, { content: 'Pronto' });
    assert.equal(blocked.status, 422);
    assert.match(blocked.body.message, /Limpeza interna feita/);
    const html = await page(tech, url);
    assert.match(html, /Ainda não dá para solucionar/);
    const ids = [...new Set([...html.matchAll(/answers\[(\d+)\]/g)].map((m) => m[1]))];
    assert.equal(ids.length, 5);
    const invalid = await tech.post(`${url}/formulario`, { [`answers[${ids[1]}]`]: 'quente' });
    assert.equal(invalid.status, 422);
    const saved = await tech.post(`${url}/formulario`, { [`answers[${ids[0]}]`]: '1', [`answers[${ids[1]}]`]: '41,5', [`answers[${ids[2]}]`]: 'Bom' });
    assert.equal(saved.status, 200, JSON.stringify(saved.body));
    assert.match(await page(tech, url), /value="41,5"/);
    const solved = await tech.post(`${url}/solucao`, { content: 'Preventiva concluída', solutiontypes_id: 1 }, { files: [['final.png', image()]] });
    assert.equal(solved.status, 200, JSON.stringify(solved.body));
    const after = await page(tech, url);
    assert.match(after, /summary status-(solved|closed)/);
    assert.match(after, /final\.png/);
});
await test('soluciona chamado comum', async () => {
    assert.equal((await tech.post(`/chamado/${tech.ticket}/solucao`, { content: 'Resolvido' })).status, 200);
    assert.equal((await tech.post(`/chamado/${tech.ticket}/solucao`, { content: 'De novo' })).status, 403);
});

await test('assume chamado do grupo', async () => {
    assert.equal((await tech.post('/chamado/2/assumir')).status, 200);
    assert.match(await page(tech, '/'), /Sem internet na sala/);
    assert.equal((await tech.post('/chamado/2/assumir')).status, 403);
});

await test('ficha do equipamento', async () => {
    assert.match(await page(tech, '/equipamento?tipo=Computer&id=1'), /INV-0012/);
    await page(tech, '/equipamento?tipo=User&id=2', 404);
});
await test('vincula equipamento uma vez só', async () => {
    assert.equal((await tech.post('/chamado/2/equipamento', { equipment: 'Computer:1' })).status, 200);
    assert.equal((await tech.post('/chamado/2/equipamento', { equipment: 'Computer:1' })).status, 422);
    assert.equal((await tech.post('/chamado/2/equipamento', { equipment: 'User:2' })).status, 422);
});
await test('buscas dos seletores', async () => {
    assert.ok((await tech.json('/busca/categoria?q=Re&tipo=1')).body.items.length >= 1);
    assert.equal((await tech.json('/busca/local?q=Sala')).body.items[0].text, 'Bloco A > Sala 12');
    assert.ok((await tech.json('/busca/requerente?q=Bruno')).body.items.length >= 1);
    for (const text of ['recep', 'INV-0012', 'sn-4471']) {
        assert.equal((await tech.json(`/busca/equipamento?q=${text}`)).body.items[0]?.id, 'Computer:1', text);
    }
    assert.ok((await tech.json('/busca/entidade')).body.items.length >= 2);
});

await test('relatório em PDF', async () => {
    for (const id of [1, RECURRENT, tech.ticket]) {
        const response = await tech.get(`/chamado/${id}/relatorio`);
        assert.equal(response.status, 200);
        assert.equal(Buffer.from(await response.arrayBuffer()).subarray(0, 5).toString(), '%PDF-');
    }
});

await test('somente leitura: vê, mas nenhuma ação passa', async () => {
    const html = await page(reader, '/chamado/1');
    assert.doesNotMatch(html, /data-open="(acompanhamento|tarefa|anexo|solucao)"/);
    for (const [path, fields] of [['acompanhamento', { content: 'x' }], ['tarefa', { content: 'x' }], ['solucao', { content: 'x' }], ['assumir', {}], ['equipamento', { equipment: 'Computer:1' }], ['formulario', {}]]) {
        assert.equal((await reader.post(`/chamado/1/${path}`, fields)).status, 403, path);
    }
    assert.equal((await reader.post('/chamado/1/anexo', {}, { files: [['a.png', PNG]] })).status, 403);
    assert.equal((await reader.post('/novo', { entities_id: 0, type: 1, name: 'x', content: 'x' })).status, 403);
    await page(reader, '/novo', 403);
});
await test('autoatendimento não entra', async () => {
    for (const path of ['/', '/agenda', '/chamado/1', '/novo', '/equipamento?tipo=Computer&id=1', '/chamado/1/relatorio']) await page(requester, path, 403);
    assert.equal((await requester.json('/token')).status, 403);
    assert.equal((await requester.post('/chamado/1/acompanhamento', { content: 'x' })).status, 403);
});
await test('POST sem token CSRF é recusado', async () => {
    assert.equal((await tech.post('/chamado/1/acompanhamento', { content: 'x' }, { token: 'falso' })).status, 403);
});

console.log(failures ? `\n${failures} teste(s) falharam` : '\nTudo certo');
process.exit(failures ? 1 : 0);
