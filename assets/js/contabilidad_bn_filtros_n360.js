(() => {
    const periodForm = document.querySelector('#bn-consolidation-form');
    if (periodForm) {
        const mode = periodForm.elements.consolidado;
        const syncPeriod = () => {
            periodForm.elements.anio.disabled = mode.value === 'todos';
            periodForm.elements.mes.disabled = mode.value !== 'mes';
        };
        mode.addEventListener('change', syncPeriod);
        syncPeriod();
    }

    const table = document.querySelector('#bn-archive-tables');
    const dialog = document.querySelector('#bn-filter-dialog');
    if (!table || !dialog) return;

    const context = new URL(table.dataset.bnContext, location.href);
    const state = JSON.parse(table.dataset.bnGrid);
    const form = dialog.querySelector('#bn-filter-form');
    const title = dialog.querySelector('#bn-filter-title');
    const order = dialog.querySelector('#bn-filter-order');
    const range = dialog.querySelector('#bn-filter-range');
    const min = dialog.querySelector('#bn-filter-min');
    const max = dialog.querySelector('#bn-filter-max');
    const search = dialog.querySelector('#bn-filter-search');
    const values = dialog.querySelector('#bn-filter-values');
    const status = dialog.querySelector('#bn-filter-status');
    const errorBox = dialog.querySelector('#bn-filter-error');
    const selectedLabel = dialog.querySelector('#bn-filter-selected');
    const more = dialog.querySelector('#bn-filter-more');
    const typeLabels = { MOVIMIENTO: 'Movimiento', SALDO_ANTERIOR: 'Saldo anterior', TOTAL: 'Total' };
    const cache = new Map();
    let trigger, column, selection, term, page, pending;
    let displayed = new Set();
    let saving = false;

    function formatValue(value) {
        if (value === null || value === '') return '(Vacío)';
        if (column === 'dia') return value.split('-').reverse().join('/');
        if (column === 'tipo_fila') return typeLabels[value] ?? value;
        return value;
    }

    function updateSelected() {
        selectedLabel.textContent = selection.size ? selection.size + ' seleccionados' : 'Todos los valores';
    }

    function appendValues(items) {
        const fragment = document.createDocumentFragment();
        for (const value of items) {
            if (displayed.has(value)) continue;
            displayed.add(value);
            const label = document.createElement('label');
            const input = document.createElement('input');
            const text = document.createElement('span');
            input.type = 'checkbox';
            input.checked = selection.has(value);
            input.addEventListener('change', () => {
                if (input.checked) selection.add(value);
                else selection.delete(value);
                updateSelected();
            });
            text.textContent = formatValue(value);
            label.append(input, text);
            fragment.append(label);
        }
        values.append(fragment);
    }

    async function fetchJson(url, options) {
        const response = await fetch(url, options);
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.error || 'No se pudo completar la consulta.');
        return data;
    }

    async function loadValues(nextPage) {
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        more.hidden = true;
        errorBox.textContent = '';
        status.textContent = 'Consultando valores…';
        if (nextPage === 1) {
            values.replaceChildren();
            displayed = new Set();
            if (!term) appendValues(selection);
        }
        const key = JSON.stringify([column, term, nextPage]);
        try {
            let data = cache.get(key);
            if (!data) {
                const url = new URL(context);
                url.searchParams.set('accion', 'valores');
                url.searchParams.set('columna', column);
                url.searchParams.set('valor_buscar', term);
                url.searchParams.set('valor_pagina', nextPage);
                data = await fetchJson(url, { signal: controller.signal });
                cache.set(key, data);
            }
            if (controller.signal.aborted) return;
            appendValues(data.values);
            page = nextPage;
            more.hidden = !data.next;
            status.textContent = displayed.size ? '' : 'No se encontraron valores.';
        } catch (error) {
            if (!controller.signal.aborted) {
                status.textContent = '';
                errorBox.textContent = error.message;
            }
        }
    }

    function openFilter(button) {
        const filter = state.filters[button.dataset.bnFilter] ?? {};
        trigger = button;
        column = button.dataset.bnFilter;
        selection = new Set(filter.values ?? []);
        term = '';
        page = 1;
        title.textContent = 'Filtrar ' + button.dataset.bnLabel;
        search.value = '';
        order.value = state.sort.column === column ? state.sort.direction : '';
        range.hidden = button.dataset.bnType === 'texto';
        for (const field of [min, max]) {
            field.type = button.dataset.bnType === 'fecha' ? 'date' : 'number';
            field.step = button.dataset.bnType === 'importe' ? '0.01' : '1';
        }
        min.value = filter.min ?? '';
        max.value = filter.max ?? '';
        updateSelected();
        dialog.showModal();
        search.focus();
        loadValues(1);
    }

    async function applyFilter(clearColumn = false) {
        if (saving) return;
        saving = true;
        const buttons = [...form.querySelectorAll('button')];
        buttons.forEach(button => { button.disabled = true; });
        errorBox.textContent = '';
        const filters = { ...state.filters };
        let sort = { ...state.sort };
        delete filters[column];
        if (sort.column === column) sort = {};
        if (!clearColumn) {
            const filter = {};
            if (selection.size) filter.values = [...selection];
            if (!range.hidden && min.value) filter.min = min.value;
            if (!range.hidden && max.value) filter.max = max.value;
            if (Object.keys(filter).length) filters[column] = filter;
            if (order.value) sort = { column, direction: order.value };
        }
        try {
            const data = await fetchJson(context, {
                method: 'POST',
                body: new URLSearchParams({
                    accion: 'filtros',
                    csrf_token: table.dataset.bnCsrf,
                    estado: JSON.stringify({ filters, sort }),
                }),
            });
            const url = new URL(context);
            if (data.filtro) url.searchParams.set('filtro', data.filtro);
            else url.searchParams.delete('filtro');
            url.searchParams.set('tabla', 'detallado');
            url.hash = 'bn-movimientos';
            location.assign(url);
        } catch (error) {
            errorBox.textContent = error.message;
            saving = false;
            buttons.forEach(button => { button.disabled = false; });
        }
    }

    for (const button of table.querySelectorAll('[data-bn-filter]')) {
        button.addEventListener('click', () => openFilter(button));
    }
    const runSearch = () => {
        term = search.value.trim();
        loadValues(1);
    };
    dialog.querySelector('#bn-filter-search-button').addEventListener('click', runSearch);
    search.addEventListener('keydown', event => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        runSearch();
    });
    more.addEventListener('click', () => loadValues(page + 1));
    dialog.querySelector('#bn-filter-clear').addEventListener('click', () => applyFilter(true));
    dialog.querySelector('[data-bn-filter-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', event => {
        if (saving) event.preventDefault();
    });
    dialog.addEventListener('close', () => {
        pending?.abort();
        trigger?.focus();
    });
    window.addEventListener('pageshow', event => {
        if (!event.persisted || !saving) return;
        saving = false;
        form.querySelectorAll('button').forEach(button => { button.disabled = false; });
        if (dialog.open) dialog.close();
    });
    form.addEventListener('submit', event => {
        event.preventDefault();
        applyFilter();
    });
})();
