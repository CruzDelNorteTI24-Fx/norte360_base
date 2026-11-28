(() => {
    function setupTabs(view) {
        const tabs = [...view.querySelectorAll('[role="tab"]')];
        function selectTab(selected, updateUrl = false) {
            for (const tab of tabs) {
                const active = tab === selected;
                tab.setAttribute('aria-selected', String(active));
                tab.tabIndex = active ? 0 : -1;
                document.getElementById(tab.getAttribute('aria-controls')).hidden = !active;
            }
            if (updateUrl && selected instanceof HTMLAnchorElement) {
                window.history.replaceState(window.history.state, '', selected.href);
            }
        }
        tabs.forEach((tab, index) => {
            tab.addEventListener('click', (event) => {
                if (tab instanceof HTMLAnchorElement && (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey)) return;
                event.preventDefault();
                selectTab(tab, true);
            });
            tab.addEventListener('keydown', (event) => {
                const steps = {
                    ArrowLeft: (index + tabs.length - 1) % tabs.length,
                    ArrowRight: (index + 1) % tabs.length,
                    Home: 0, End: tabs.length - 1, ' ': index,
                };
                if (!Object.hasOwn(steps, event.key)) return;
                event.preventDefault();
                const next = tabs[steps[event.key]];
                selectTab(next, true);
                next.focus();
            });
        });
        selectTab(tabs.find(tab => tab.getAttribute('aria-selected') === 'true') ?? tabs[0]);
        return () => selectTab(tabs[0]);
    }

    const archive = document.querySelector('#bn-archive-tables');
    if (archive) setupTabs(archive);

    const form = document.querySelector('#bn-import');
    if (!form) return;

    const input = form.querySelector('#bn-file');
    const validate = form.querySelector('#bn-validate');
    const confirm = form.querySelector('#bn-confirm');
    const fingerprint = form.elements.archivo_sha256;
    const status = form.querySelector('#bn-validation');
    const preview = form.querySelector('#bn-preview');
    const previewRows = form.querySelector('#bn-preview-rows');
    const previewSummaryRows = form.querySelector('#bn-preview-summary-rows');
    const previewTotals = preview.querySelectorAll('[data-bn-total]');
    const sampleCaption = preview.querySelector('#bn-preview-sample-caption');
    const resetTabs = setupTabs(preview);
    const formatCount = new Intl.NumberFormat('es-PE', { useGrouping: 'always' });
    const types = { SALDO_ANTERIOR: 'Saldo anterior', MOVIMIENTO: 'Movimiento', TOTAL: 'Total' };

    function clearPreview() {
        fingerprint.value = '';
        confirm.disabled = true;
        preview.hidden = true;
        resetTabs();
        previewRows.replaceChildren();
        previewSummaryRows.replaceChildren();
        previewTotals.forEach(cell => { cell.textContent = ''; });
        status.textContent = '';
        status.className = 'bn-validation mb-0';
    }

    function showRows(body, rows, isSummary) {
        const headers = [...body.closest('table').tHead.rows[0].cells];
        const fragment = document.createDocumentFragment();
        for (const row of rows) {
            const tr = document.createElement('tr');
            const specialRow = !isSummary && row.tipo_fila !== 'MOVIMIENTO';
            if (specialRow) tr.className = 'bn-summary-row';
            for (const header of headers) {
                const key = header.dataset.bnColumn;
                const cell = document.createElement(isSummary && key === 'dia' ? 'th' : 'td');
                if (cell.tagName === 'TH') cell.scope = 'row';
                cell.className = 'bn-cell--' + key;
                if (header.classList.contains('text-end')) cell.classList.add('text-end', 'text-nowrap');
                let value = row[key] ?? '';
                if (key === 'dia' && value) value = value.split('-').reverse().join('/');
                if (key === 'movimientos') value = formatCount.format(value);
                if (key === 'saldos' && isSummary && value === '') value = '—';
                if (key === 'tipo_fila') value = types[value];
                if (specialRow && key === 'tipo_fila') {
                    const badge = document.createElement('span');
                    badge.className = 'trace-status bn-summary-type';
                    badge.textContent = value;
                    cell.append(badge);
                } else {
                    cell.textContent = value;
                }
                tr.append(cell);
            }
            fragment.append(tr);
        }
        body.replaceChildren(fragment);
    }

    function showPreview(data) {
        showRows(previewSummaryRows, data.resumen.dias, true);
        showRows(previewRows, data.muestra, false);
        for (const cell of previewTotals) {
            const field = cell.dataset.bnTotal;
            const value = data.resumen.total[field];
            cell.textContent = field === 'movimientos' ? formatCount.format(value) : value;
        }
        sampleCaption.textContent = 'Muestra de ' + formatCount.format(data.muestra.length) +
            ' de ' + formatCount.format(data.filas) + ' filas de Movimientos';
        const count = (type) => formatCount.format(data.conteo[type]);
        status.textContent = [
            formatCount.format(data.filas) + ' filas válidas',
            count('MOVIMIENTO') + ' movimientos',
            count('SALDO_ANTERIOR') + ' de saldo anterior',
            count('TOTAL') + ' de total',
            data.desde + ' al ' + data.hasta,
        ].join(' · ');
        status.classList.add('text-success');
        preview.hidden = false;
        fingerprint.value = data.sha256;
        confirm.disabled = false;
    }

    input.addEventListener('change', () => {
        clearPreview();
        validate.disabled = input.files.length === 0;
    });

    validate.addEventListener('click', async () => {
        clearPreview();
        if (input.files.length === 0) return;

        const body = new FormData(form);
        body.set('accion', 'validar');
        status.textContent = 'Validando la hoja Movimientos…';
        form.setAttribute('aria-busy', 'true');
        input.disabled = validate.disabled = true;
        try {
            const response = await fetch(form.action, { method: 'POST', body, headers: { Accept: 'application/json' } });
            const data = response.headers.get('Content-Type')?.includes('application/json') ? await response.json() : {};
            if (!response.ok || !data.sha256) {
                const fallback = response.status === 413 ? 'El archivo supera el tamaño permitido por el servidor.'
                    : 'No se pudo validar el Excel. Intenta nuevamente.';
                throw new Error(data.error || fallback);
            }
            showPreview(data);
        } catch (error) {
            status.textContent = error.message || 'No se pudo validar el Excel.';
            status.classList.add('text-danger');
        } finally {
            form.removeAttribute('aria-busy');
            input.disabled = false;
            validate.disabled = input.files.length === 0;
        }
    });

    form.addEventListener('submit', (event) => {
        if (!fingerprint.value || confirm.disabled) {
            event.preventDefault();
            return;
        }
        confirm.disabled = validate.disabled = true;
        status.textContent = 'Guardando el estado de cuenta…';
        form.setAttribute('aria-busy', 'true');
    });
})();
