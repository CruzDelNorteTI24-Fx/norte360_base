(() => {
    const form = document.querySelector('#pje-import-form');
    const validate = document.querySelector('#pje-validate');
    const confirm = document.querySelector('#pje-confirm');
    const status = document.querySelector('#pje-import-status');
    const preview = document.querySelector('#pje-import-preview');
    const summary = document.querySelector('#pje-import-summary');
    const issues = document.querySelector('#pje-import-issues');
    const rows = document.querySelector('#pje-preview-rows');
    const caption = document.querySelector('#pje-preview-caption');
    const soles = new Intl.NumberFormat('es-PE', { style: 'currency', currency: 'PEN' });
    const numbers = new Intl.NumberFormat('es-PE');
    let ready = false;
    let warnings = 0;
    let busy = false;

    function setStatus(message, danger = false) {
        status.textContent = message;
        status.className = danger ? 'alert alert-danger' : 'alert alert-info';
        status.hidden = !message;
    }

    function showIssues(title, count, list) {
        if (!count) return;
        const details = document.createElement('details');
        details.className = 'mb-2';
        const heading = document.createElement('summary');
        heading.textContent = title + ' (' + numbers.format(count) + ')';
        const ul = document.createElement('ul');
        list.forEach(({ line, message }) => {
            const item = document.createElement('li');
            item.textContent = (line ? 'Fila ' + line + ' · ' : '') + message;
            ul.append(item);
        });
        if (count > list.length) {
            const item = document.createElement('li');
            item.textContent = 'Se muestran las primeras ' + list.length + ' incidencias.';
            ul.append(item);
        }
        details.open = title === 'Errores';
        details.append(heading, ul);
        issues.append(details);
    }

    function render(report) {
        preview.hidden = false;
        summary.textContent = [
            numbers.format(report.rows) + ' filas',
            numbers.format(report.documents) + ' comprobantes',
            numbers.format(report.grouped) + ' grupos de factura',
            numbers.format(report.notes) + ' notas',
            'Total ' + soles.format(report.total / 100),
            'Detracción ' + soles.format(report.detraccion / 100),
        ].join(' · ');
        issues.replaceChildren();
        showIssues('Errores', report.errors, report.errorsList);
        showIssues('Advertencias', report.warnings, report.warningsList);

        rows.replaceChildren();
        caption.textContent = 'Vista previa de ' + report.sample.length + ' filas';
        report.sample.forEach((row) => {
            const tr = document.createElement('tr');
            const total = row.total === '' ? '' : soles.format(Number(row.total));
            const detraccion = row.detraccion === '' ? '' : soles.format(Number(row.detraccion));
            [row.line, row.ruc, row.type, row.date, row.number, row.plate, total, detraccion, row.reference]
                .forEach((value) => {
                    const td = document.createElement('td');
                    td.textContent = value;
                    tr.append(td);
                });
            rows.append(tr);
        });
    }

    async function request(action) {
        if (busy || (action === 'import' && !ready)) return;
        if (action === 'import' && warnings && !window.confirm('El archivo tiene advertencias. ¿Deseas continuar con la importación?')) return;
        const data = new FormData(form);
        data.set('action', action);
        if (action === 'import' && warnings) data.set('warnings', '1');
        busy = true;
        form.querySelectorAll('input, button').forEach((control) => { control.disabled = true; });
        setStatus(action === 'validate' ? 'Validando el Excel…' : 'Importando comprobantes…');
        try {
            const response = await fetch(form.action, { method: 'POST', body: data });
            const result = await response.json();
            if (result.saved) {
                window.location.replace(window.location.pathname);
                return;
            }
            if (result.report) {
                render(result.report);
                ready = !result.report.errors && (response.ok || (action === 'import' && response.status === 409));
                warnings = result.report.warnings;
            } else {
                ready = false;
                preview.hidden = true;
            }
            setStatus(result.message, !response.ok || Boolean(result.report?.errors));
        } catch {
            ready = false;
            preview.hidden = true;
            setStatus('No se pudo completar la solicitud. Vuelve a validar el archivo.', true);
        } finally {
            busy = false;
            form.querySelectorAll('input, button').forEach((control) => { control.disabled = false; });
            validate.disabled = false;
            confirm.disabled = !ready;
        }
    }

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        request('validate');
    });
    confirm.addEventListener('click', () => request('import'));
    form.addEventListener('input', () => {
        ready = false;
        confirm.disabled = true;
        preview.hidden = true;
        setStatus('');
    });
})();

