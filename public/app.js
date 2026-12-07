/* Técnico Móvel: comportamento das telas, sem dependências. */
(() => {
    'use strict';

    const base = document.body.dataset.base;
    const $ = (selector, root = document) => root.querySelector(selector);
    const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
    const el = (tag, props = {}, ...children) => {
        const node = Object.assign(document.createElement(tag), props);
        node.append(...children);
        return node;
    };
    // O armazenamento pode estar bloqueado (navegação privada); nada aqui depende dele.
    const store = {
        get(key) { try { return sessionStorage.getItem(key); } catch { return null; } },
        set(key, value) { try { sessionStorage.setItem(key, value); } catch { /* segue sem rascunho */ } },
        del(key) { try { sessionStorage.removeItem(key); } catch { /* idem */ } },
    };

    /* ---------- Avisos ---------- */
    const toast = $('#aviso');
    let toastTimer;
    function notify(message) {
        // Um <dialog> aberto cobre o resto da página; o aviso precisa ir para dentro dele.
        ($('dialog[open]') || document.body).append(toast);
        toast.textContent = message;
        toast.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { toast.hidden = true; }, 4500);
    }
    const pendingToast = store.get('aviso');
    if (pendingToast) {
        store.del('aviso');
        notify(pendingToast);
    }

    /* ---------- Rede ---------- */
    class Failure extends Error {
        constructor(message, expired = false) {
            super(message);
            this.expired = expired;
        }
    }

    async function request(path, options = {}) {
        let response;
        try {
            response = await fetch(path.startsWith('/') || path.startsWith('http') ? path : `${base}/${path}`, {
                credentials: 'same-origin',
                ...options,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...options.headers },
            });
        } catch (error) {
            if (error.name === 'AbortError') throw error;
            throw new Failure('Sem conexão. O que você preencheu continua aqui: tente de novo.');
        }
        const body = await response.json().catch(() => ({}));
        if (response.ok) return body;
        if (response.status === 401) throw new Failure('Sua sessão terminou. Entre de novo em outra aba e volte aqui para enviar.', true);
        if (response.status === 403) throw new Failure('Seu perfil não permite esta ação.');
        if (response.status === 413) throw new Failure('Os arquivos são grandes demais para o servidor. Envie menos por vez.');
        throw new Failure(body.message || `O GLPI não concluiu o pedido (erro ${response.status}).`);
    }

    function showError(form, failure) {
        const box = $('.form-error', form);
        box.textContent = failure.message;
        if (failure.expired) {
            box.append(' ', el('a', { href: `${base}/entrar`, target: '_blank', rel: 'noopener', textContent: 'Entrar' }));
        }
        box.hidden = false;
        box.scrollIntoView({ block: 'nearest' });
    }

    /* ---------- Envio de formulários ---------- */
    const newKey = () => Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
    const draftKey = (field) => `rascunho:${location.pathname}:${field.form.getAttribute('action')}:${field.name}`;
    const dirty = new Set();

    $$('form[data-send]').forEach((form) => {
        let key = newKey();
        let sending = false;
        // Mesmo conteúdo reenviado usa a mesma chave, e o servidor não grava em dobro.
        const changed = () => { key = newKey(); dirty.add(form); };
        form.addEventListener('input', changed);
        form.addEventListener('change', changed);
        form.noValidate = true;

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (sending) return;
            const empty = $$('[required]', form).find((field) => !field.value.trim());
            if (empty) {
                showError(form, new Failure(`Preencha “${empty.closest('.field').firstElementChild.textContent.trim()}”.`));
                empty.focus();
                return;
            }

            sending = true;
            const button = event.submitter || $('button.primary', form);
            const label = button?.innerHTML;
            if (button) {
                button.disabled = true;
                button.textContent = 'Enviando…';
            }
            $('.form-error', form).hidden = true;
            try {
                await form.preparing;
                const data = new FormData(form);
                (form.files_ || []).forEach((file) => data.append('arquivos[]', file, file.name));
                const { token } = await request('token');
                const result = await request(form.getAttribute('action'), {
                    method: 'POST',
                    body: data,
                    headers: { 'X-Glpi-Csrf-Token': token, 'X-Envio-Id': key },
                });
                $$('[data-draft]', form).forEach((field) => store.del(draftKey(field)));
                dirty.clear();
                store.set('aviso', result.message || 'Pronto.');
                if (result.redirect) location.replace(result.redirect);
                else location.reload();
            } catch (failure) {
                sending = false;
                if (button) {
                    button.disabled = false;
                    button.innerHTML = label;
                }
                $$('[data-autosend]', form).forEach((box) => { box.checked = box.defaultChecked; });
                showError(form, failure);
            }
        });
    });

    $$('[data-autosend]').forEach((box) => box.addEventListener('change', () => box.form.requestSubmit()));

    // No Android, abrir a câmera pode descarregar a página: o texto volta do rascunho.
    $$('[data-draft]').forEach((field) => {
        const saved = store.get(draftKey(field));
        if (saved) {
            field.value = saved;
            dirty.add(field.form);
        }
        field.addEventListener('input', () => store.set(draftKey(field), field.value));
    });

    window.addEventListener('beforeunload', (event) => {
        if (dirty.size) event.preventDefault();
    });

    /* ---------- Aparência ---------- */
    $$('[data-theme-choice]').forEach((radio) => {
        radio.checked = radio.value === window.tecnicomovelTheme.choice;
        radio.addEventListener('change', () => { window.tecnicomovelTheme.choice = radio.value; });
    });

    /* ---------- Folhas ---------- */
    document.addEventListener('click', (event) => {
        const opener = event.target.closest('[data-open]');
        if (opener) {
            opener.closest('dialog')?.close();
            document.getElementById(opener.dataset.open).showModal();
            return;
        }
        if (event.target.closest('[data-close]') || event.target.matches('dialog.sheet')) {
            event.target.closest('dialog').close();
        }
    });

    // Volta para a lista com a fila e o filtro de antes, quando foi dela que se veio.
    $('[data-back]')?.addEventListener('click', (event) => {
        if (document.referrer.startsWith(location.origin + base) && document.referrer !== location.href && history.length > 1) {
            event.preventDefault();
            history.back();
        }
    });
    // A lista restaurada pelo navegador pode estar velha.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) location.reload();
    });

    document.addEventListener('click', async (event) => {
        const more = event.target.closest('[data-more]');
        if (!more) return;
        more.disabled = true;
        more.textContent = 'Carregando…';
        try {
            const response = await fetch(more.dataset.more, { credentials: 'same-origin' });
            if (!response.ok || response.redirected) throw new Error();
            more.closest('li').outerHTML = await response.text();
        } catch {
            more.disabled = false;
            more.textContent = 'Não carregou. Tentar de novo';
        }
    });

    /* ---------- Fotos e arquivos ---------- */
    const MAX_SIDE = 1920;

    async function shrink(file) {
        if (!/^image\/(jpeg|png|webp|heic|heif)$/.test(file.type) || file.size < 400 * 1024) return file;
        try {
            const bitmap = await createImageBitmap(file);
            const scale = Math.min(1, MAX_SIDE / Math.max(bitmap.width, bitmap.height));
            const canvas = el('canvas', { width: Math.round(bitmap.width * scale), height: Math.round(bitmap.height * scale) });
            const context = canvas.getContext('2d');
            context.fillStyle = '#fff';
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            bitmap.close();
            const blob = await new Promise((resolve) => { canvas.toBlob(resolve, 'image/jpeg', 0.85); });
            if (!blob || blob.size >= file.size) return file;
            return new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' });
        } catch {
            return file; // formato que o navegador não abre: vai o original
        }
    }

    $$('[data-files]').forEach((area) => {
        const form = area.closest('form');
        const thumbs = $('[data-thumbs]', area);
        form.files_ = [];
        form.preparing = Promise.resolve();

        async function add(original) {
            const file = await shrink(original);
            form.files_.push(file);
            const item = el('li', {}, file.name);
            if (file.type.startsWith('image/')) {
                const image = el('img', { src: URL.createObjectURL(file), alt: file.name });
                image.onload = () => URL.revokeObjectURL(image.src);
                item.append(image);
            }
            const remove = el('button', { type: 'button', textContent: '×', ariaLabel: `Remover ${file.name}` });
            remove.onclick = () => {
                form.files_.splice(form.files_.indexOf(file), 1);
                item.remove();
                form.dispatchEvent(new Event('change'));
            };
            item.append(remove);
            thumbs.append(item);
        }

        $$('input[type=file]', area).forEach((input) => input.addEventListener('change', () => {
            // Uma de cada vez: mantém a ordem e não enche a memória do celular.
            for (const file of input.files) form.preparing = form.preparing.then(() => add(file));
            input.value = '';
        }));
    });

    /* ---------- Seletor com busca ---------- */
    function optionButton(item, choose) {
        const button = el('button', { type: 'button' }, item.text);
        if (item.detail) button.append(el('small', { textContent: item.detail }));
        button.onclick = () => choose(item);
        return button;
    }

    function openPicker(button) {
        const { picker, title } = button.dataset;
        const form = button.form;
        let timer;
        let controller;

        const input = el('input', { type: 'search', placeholder: 'Buscar', ariaLabel: `Buscar: ${title}` });
        const options = el('div', { className: 'options' });
        const tools = el('div', { className: 'picker-tools' }, input);
        const body = el('div', { className: 'sheet-body' }, tools, options);
        const close = el('button', { type: 'button', className: 'icon-button', textContent: '✕', ariaLabel: 'Fechar' });
        const dialog = el('dialog', { className: 'sheet tall', ariaLabel: title },
            el('div', { className: 'sheet-head' }, el('h2', { textContent: title }), close), body);
        close.onclick = () => dialog.close();
        dialog.onclose = () => { document.body.append(toast); dialog.remove(); };

        const choose = (item) => {
            setPicker(button, item);
            dialog.close();
            form.dispatchEvent(new Event('change'));
            button.dispatchEvent(new CustomEvent('picked', { bubbles: true }));
            if ('submit' in button.dataset) form.requestSubmit();
        };

        async function search() {
            controller?.abort();
            controller = new AbortController();
            const text = input.value.trim();
            if (picker === 'equipamento' && !text) {
                options.replaceChildren(el('p', { className: 'muted', textContent: 'Digite nome, inventário ou série.' }));
                return;
            }
            const query = new URLSearchParams({ q: text });
            const entity = form.elements.entities_id?.value;
            if (entity) query.set('entidade', entity);
            if (form.elements.type) query.set('tipo', form.elements.type.value);
            try {
                const { items } = await request(`busca/${picker}?${query}`, { signal: controller.signal });
                options.replaceChildren(...items.map((item) => optionButton(item, choose)));
                if (!items.length) options.append(el('p', { className: 'muted', textContent: 'Nada encontrado.' }));
                if (!text && button.dataset.value && button.dataset.value !== '0' && !('required' in button.dataset)) {
                    options.prepend(optionButton({ id: '', text: 'Limpar escolha' }, () => choose({ id: '', text: '' })));
                }
            } catch (failure) {
                if (failure.name !== 'AbortError') options.replaceChildren(el('p', { className: 'muted', textContent: failure.message }));
            }
        }
        input.oninput = () => { clearTimeout(timer); timer = setTimeout(search, 250); };

        document.body.append(dialog);
        dialog.showModal();
        search();
    }

    function setPicker(button, { id, text }) {
        button.dataset.value = id || (button.dataset.picker === 'entidade' ? '0' : '');
        if (!('submit' in button.dataset)) button.textContent = text;
        let hidden = button.parentElement.querySelector(`input[name="${button.dataset.name}"]`);
        if (!hidden) {
            hidden = el('input', { type: 'hidden', name: button.dataset.name });
            button.after(hidden);
        }
        hidden.value = button.dataset.value;
        hidden.disabled = hidden.value === '';
    }

    $$('[data-picker]').forEach((button) => {
        if (button.dataset.value) setPicker(button, { id: button.dataset.value, text: button.textContent.trim() });
        else if (!('submit' in button.dataset)) button.textContent = '';
        button.addEventListener('click', () => openPicker(button));
    });

    /* ---------- Novo chamado: o modelo do GLPI manda nos campos ---------- */
    const newForm = $('form[data-new]');
    if (newForm) {
        const pickers = ['itilcategories_id', 'locations_id', '_users_id_requester'];
        const fieldOf = (name) => $(`[data-field="${name}"]`, newForm);
        const controlOf = (name) => $(`[data-name="${name}"]`, newForm) || newForm.elements[name];
        const read = (name) => (pickers.includes(name) ? controlOf(name).dataset.value || '' : String(controlOf(name).value));
        let filled = {}; // último valor que o modelo colocou em cada campo
        let sequence = 0;

        const write = (name, value) => {
            if (pickers.includes(name)) setPicker(controlOf(name), value);
            else controlOf(name).value = value;
            filled[name] = read(name);
        };

        function apply(rules, first) {
            for (const [name, value] of Object.entries(rules.values)) {
                // Não passa por cima do que o técnico já preencheu.
                const untouched = filled[name] === undefined ? read(name) === '' : read(name) === filled[name];
                const forced = rules.readonly.includes(name);
                if (first ? (untouched || name === 'type' || name === 'urgency') : (forced || untouched)) {
                    if (name !== 'type' || first || rules.predefined.includes('type')) write(name, value);
                }
            }
            $$('[data-field]', newForm).forEach((field) => {
                const name = field.dataset.field;
                field.hidden = rules.hidden.includes(name);
                const locked = rules.readonly.includes(name);
                $$('input:not([type=hidden]), select, textarea, button', field).forEach((control) => { control.disabled = locked; });
                const label = field.matches('.check') ? null : $('legend, .field > span, :scope > span', field);
                if (label) {
                    $('em', label)?.remove();
                    if (rules.mandatory.includes(name)) label.append(' ', el('em', { textContent: 'obrigatório' }));
                }
            });
            const notice = $('[data-unsupported]', newForm);
            notice.hidden = !rules.unsupported.length;
            $('p', notice).textContent = `Este modelo exige campos que só existem na tela completa: ${rules.unsupported.join(', ')}.`;
        }

        async function refresh() {
            const turn = ++sequence;
            const select = newForm.elements.template;
            const query = new URLSearchParams({
                entidade: newForm.elements.entities_id.value,
                modelo: select.value,
                tipo: newForm.elements.type.value,
                categoria: read('itilcategories_id') || '0',
            });
            try {
                const rules = await request(`novo/campos?${query}`);
                if (turn !== sequence) return;
                const chosen = select.value;
                select.replaceChildren(select.options[0], ...rules.templates.map((t) => el('option', { value: t.id, textContent: t.text })));
                select.value = rules.templates.some((t) => String(t.id) === chosen) ? chosen : '0';
                select.closest('[data-templates]').hidden = !rules.templates.length;
                apply(rules, false);
            } catch (failure) {
                if (turn === sequence) showError(newForm, failure);
            }
        }

        apply(JSON.parse(newForm.dataset.rules), true);
        newForm.elements.template.addEventListener('change', refresh);
        $$('input[name=type]', newForm).forEach((radio) => radio.addEventListener('change', () => {
            setPicker(controlOf('itilcategories_id'), { id: '', text: '' }); // a categoria depende do tipo
            filled.itilcategories_id = '';
            refresh();
        }));
        newForm.addEventListener('picked', (event) => {
            const { name } = event.target.dataset;
            if (name === 'entities_id') {
                for (const dependent of ['itilcategories_id', 'locations_id']) {
                    setPicker(controlOf(dependent), { id: '', text: '' });
                    filled[dependent] = '';
                }
                newForm.elements.template.value = '0';
            }
            if (name === 'entities_id' || name === 'itilcategories_id') refresh();
        });
    }

    /* ---------- Relatório ---------- */
    $$('[data-share]').forEach((link) => link.addEventListener('click', async (event) => {
        // Compartilhar arquivo exige HTTPS e suporte do aparelho; sem isso, o link abre o PDF.
        const probe = new File([''], 'x.pdf', { type: 'application/pdf' });
        if (!navigator.canShare?.({ files: [probe] }) || !matchMedia('(pointer: coarse)').matches) return;
        event.preventDefault();
        const label = link.lastChild;
        const text = label.textContent;
        label.textContent = 'Gerando…';
        try {
            const response = await fetch(link.href, { credentials: 'same-origin' });
            if (!response.ok || response.redirected) throw new Error();
            const file = new File([await response.blob()], link.dataset.share, { type: 'application/pdf' });
            await navigator.share({ files: [file], title: link.dataset.share });
        } catch (error) {
            if (error.name !== 'AbortError') location.href = link.href;
        } finally {
            label.textContent = text;
        }
    }));
})();
