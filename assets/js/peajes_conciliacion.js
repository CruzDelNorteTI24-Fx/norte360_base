(function (window, document) {
    'use strict';

    const report = window.N360_PEAJES_RESUMEN;
    const pdf = document.querySelector('[data-pje-summary-pdf]');
    const excel = document.querySelector('[data-pje-summary-excel]');
    if (!report || !pdf || !excel) return;

    const checkbox = document.querySelector('[data-pje-conciliacion]');
    const dialog = document.querySelector('[data-pje-conciliacion-dialog]');
    const headers = ['Período', 'Reg. peajes', 'Total peajes', 'Detracción', 'Peajes cubiertos',
        'Mov. BN', 'Cargos BN', 'Abonos BN', 'Diferencia', 'Cobertura'];
    const moneyColumns = [2, 3, 4, 6, 7, 8];
    const explanation = 'La conciliación usa el rango general de fechas. Diferencia = peajes cubiertos - (abonos - cargos). La detracción se muestra por separado.';
    const monthFormat = new Intl.DateTimeFormat('es-PE', {month: 'long', year: 'numeric', timeZone: 'UTC'});
    const coverage = {completa: 'Completa', parcial: 'Parcial', sin_estado: 'Sin estado de cuenta'};
    let reconciliation;
    let exporting = false;

    const formatDate = date => date.split('-').reverse().join('/');

    function cells(row) {
        let label = 'Total del período';
        if (row.tipo === 'dia') label = formatDate(row.fecha);
        if (row.tipo === 'mes') {
            label = 'Subtotal ' + monthFormat.format(new Date(row.fecha + '-01T00:00:00Z'));
        }
        return [label, row.registros, row.total, row.detraccion, row.total_cubierto,
            row.movimientos, row.cargos, row.abonos, row.diferencia, coverage[row.cobertura]];
    }

    function chooseArchives(selection) {
        const list = dialog.querySelector('[data-pje-conciliacion-archivos]');
        const warning = dialog.querySelector('[data-pje-conciliacion-aviso]');
        const selected = new Set(selection.elegidos.map(String));
        list.replaceChildren();
        warning.textContent = selection.aviso;
        warning.hidden = !selection.aviso;
        for (const file of selection.opciones) {
            const label = document.createElement('label');
            label.className = 'd-flex align-items-start gap-2 p-2';
            const input = document.createElement('input');
            input.className = 'form-check-input flex-shrink-0';
            input.type = 'checkbox';
            input.value = file.id;
            input.checked = selected.has(String(file.id));
            const text = document.createElement('span');
            text.textContent = file.archivo_nombre + ' · ' + formatDate(file.periodo_desde) + ' al ' + formatDate(file.periodo_hasta);
            label.append(input, text);
            list.append(label);
        }
        return new Promise(resolve => {
            const controller = new AbortController();
            const finish = (event, files) => {
                event.preventDefault();
                controller.abort();
                dialog.close();
                resolve(files);
            };
            const options = {signal: controller.signal};
            dialog.querySelector('form').addEventListener('submit', event => {
                const files = event.submitter?.value === 'continuar'
                    ? Array.from(list.querySelectorAll('input:checked'), input => input.value) : null;
                finish(event, files);
            }, options);
            dialog.addEventListener('cancel', event => finish(event, null), options);
            dialog.showModal();
        });
    }

    async function requestReconciliation() {
        const url = new URL(window.N360_PEAJES_PROVEEDOR.endpoint, window.location.href);
        url.search = new URLSearchParams({action: 'conciliacion', desde: report.filters.desde, hasta: report.filters.hasta});
        while (true) {
            const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store'});
            const result = await response.json();
            if (!response.ok || !result.ok) {
                throw new Error(result.message || 'No se pudo consultar la conciliación.');
            }
            if (!result.data.seleccion) return result.data;
            const selection = result.data.seleccion;
            const selected = await chooseArchives(selection);
            if (selected === null) return null;
            url.searchParams.set('alcance', selection.alcance);
            url.searchParams.delete('incluir[]');
            selected.forEach(id => url.searchParams.append('incluir[]', id));
        }
    }

    async function download(button) {
        if (exporting) return;
        exporting = true;
        pdf.disabled = excel.disabled = true;
        if (checkbox) checkbox.disabled = true;
        try {
            let config = report;
            if (checkbox?.checked) {
                reconciliation ||= await requestReconciliation();
                if (!reconciliation) return;
                config = {...report, conciliacion: reconciliation};
            }
            if (button === pdf) {
                await window.N360PeajesPDF.export(config, pdf);
            } else {
                window.N360PeajesExcel.export(config);
            }
        } catch (error) {
            if (typeof window.N360Loader?.toast === 'function') {
                window.N360Loader.toast('danger', error.message);
            } else {
                window.alert(error.message);
            }
        } finally {
            exporting = false;
            pdf.disabled = excel.disabled = false;
            if (checkbox) checkbox.disabled = false;
        }
    }

    window.N360PeajesConciliacion = {headers, moneyColumns, explanation, cells};
    checkbox?.addEventListener('change', () => {
        if (!checkbox.checked) reconciliation = null;
    });
    pdf.addEventListener('click', () => download(pdf));
    excel.addEventListener('click', () => download(excel));
})(window, document);
