(() => {
    'use strict';

    const form = document.querySelector('#bn-report-export');
    if (!form) return;

    const dates = document.querySelector('#bn-report-dates');
    const download = form.querySelector('button[type="submit"]');
    const status = document.querySelector('#bn-report-status');
    const formatCount = new Intl.NumberFormat('es-PE');
    const day = value => value.split('-').reverse().join('/');
    const text = value => value == null || value === '' ? '-' : String(value);
    let busy = false;

    function money(value) {
        if (value == null) return '-';
        const [whole, decimals] = String(value).split('.');
        return whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + (decimals ?? '00');
    }

    function datesChanged() {
        return ['desde', 'hasta'].some(key => dates.elements[key].value !== form.elements[key].value);
    }

    function syncAvailability() {
        const changed = datesChanged();
        const hasFiles = Number(form.dataset.files) > 0 || !!form.querySelector('input[type="checkbox"]:checked');
        download.disabled = busy || changed || !hasFiles;
        if (busy) return;
        if (changed) {
            status.textContent = 'Consulta las fechas actualizadas para generar el PDF.';
        } else if (!hasFiles) {
            status.textContent = 'Selecciona al menos un estado de cuenta.';
        } else {
            status.textContent = '';
        }
    }

    function sectionStart(doc, title, y, margin) {
        if (y + 18 > doc.internal.pageSize.getHeight() - margin.bottom) {
            doc.addPage();
            y = margin.top;
        }
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(10);
        doc.setTextColor(19, 43, 67);
        doc.text(title, margin.left, y);
        return y + 3;
    }

    async function savePdf(report) {
        const doc = await window.N360PDF.createDocument({
            orientation: 'landscape',
            useCover: false,
            title: 'REPORTE DE PEAJES - BANCO DE LA NACIÓN',
            docCode: 'N360-CONT-BN-PEAJES',
            userName: form.dataset.user,
            dateText: new Date().toLocaleString('es-PE', {timeZone: 'America/Lima'}),
            content(pdf) {
                const margin = {top: 31, right: 12.7, bottom: 20, left: 12.7};
                const styles = {
                    font: 'helvetica', fontSize: 8, cellPadding: 1.8, overflow: 'linebreak', valign: 'top',
                    lineWidth: .15, lineColor: [210, 222, 234], textColor: [15, 35, 52],
                };
                const common = {
                    margin, theme: 'grid', styles, headStyles: {fillColor: [19, 43, 67], textColor: [255, 255, 255]},
                    alternateRowStyles: {fillColor: [245, 249, 253]}, showHead: 'everyPage', rowPageBreak: 'avoid',
                };
                pdf.setFont('helvetica', 'normal');
                pdf.setFontSize(9);
                pdf.setTextColor(15, 35, 52);
                pdf.text('Período del ' + day(report.desde) + ' al ' + day(report.hasta) +
                    '  |  Archivos con movimientos de Peajes ' + formatCount.format(report.archivos), margin.left, 33);
                if (report.solapes) {
                    pdf.text('La selección incluye archivos con fechas superpuestas.', margin.left, 38);
                }
                pdf.autoTable({
                    ...common,
                    startY: sectionStart(pdf, 'Resumen por combinación', report.solapes ? 45 : 40, margin),
                    head: [['Codificación', 'N.º de cheque', 'Abono configurado (S/)', 'Movimientos', 'Total cargos (S/)', 'Total abonos (S/)']],
                    body: report.resumen.map(row => [
                        text(row.codificacion), text(row.nro_cheque), money(row.abono_configurado),
                        formatCount.format(row.movimientos), money(row.cargos), money(row.abonos),
                    ]),
                    foot: [[{content: 'Total del período', colSpan: 3}, formatCount.format(report.total.movimientos),
                        money(report.total.cargos), money(report.total.abonos)]],
                    showFoot: 'lastPage',
                    footStyles: {fillColor: [234, 246, 255], textColor: [19, 43, 67], fontStyle: 'bold'},
                    columnStyles: {2: {halign: 'right'}, 3: {halign: 'right'}, 4: {halign: 'right'}, 5: {halign: 'right'}},
                });
                const width = pdf.internal.pageSize.getWidth() - margin.left - margin.right;
                pdf.autoTable({
                    ...common,
                    startY: sectionStart(pdf, 'Detalle de movimientos', pdf.lastAutoTable.finalY + 8, margin),
                    head: [['Fecha', 'Codificación', 'N.º de cheque', 'Descripción', 'Cargos (S/)', 'Abonos (S/)', 'Archivo de origen']],
                    body: report.detalle.map(row => [
                        day(row.dia), text(row.codificacion), text(row.nro_cheque), text(row.descripcion),
                        money(row.cargos), money(row.abonos), text(row.archivo_nombre) + '\nFila Excel ' + row.fila_excel,
                    ]),
                    columnStyles: {
                        0: {cellWidth: 25}, 1: {cellWidth: 28}, 2: {cellWidth: 30}, 3: {cellWidth: width - 200},
                        4: {cellWidth: 29, halign: 'right'}, 5: {cellWidth: 29, halign: 'right'}, 6: {cellWidth: 59},
                    },
                });
            },
        });
        doc.save('PEAJES_BN_' + report.desde + '_AL_' + report.hasta + '.pdf');
    }

    dates.addEventListener('input', syncAvailability);
    form.addEventListener('change', syncAvailability);
    syncAvailability();

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (download.disabled) return;
        if (!window.N360PDF?.createDocument || typeof window.jspdf?.jsPDF?.API.autoTable !== 'function') {
            status.textContent = 'No se cargó el generador de PDF. Actualiza la página e intenta nuevamente.';
            return;
        }
        const url = new URL(form.dataset.endpoint, location.href);
        for (const [name, value] of new FormData(form)) url.searchParams.append(name, value);
        busy = true;
        download.disabled = true;
        form.setAttribute('aria-busy', 'true');
        status.textContent = 'Generando PDF…';
        let message;
        try {
            const response = await fetch(url, {headers: {Accept: 'application/json'}});
            const report = await response.json().catch(() => ({}));
            if (!response.ok || !Array.isArray(report.detalle)) {
                throw new Error(report.error || 'No se pudo consultar el reporte.');
            }
            if (report.detalle.length === 0) {
                message = 'No hay movimientos configurados como Peajes en las fechas y los archivos elegidos.';
            } else {
                await savePdf(report);
                message = 'PDF generado.';
            }
        } catch (error) {
            message = error.message || 'No se pudo generar el PDF.';
        } finally {
            busy = false;
            form.removeAttribute('aria-busy');
            syncAvailability();
            if (!datesChanged()) status.textContent = message;
        }
    });
})();
