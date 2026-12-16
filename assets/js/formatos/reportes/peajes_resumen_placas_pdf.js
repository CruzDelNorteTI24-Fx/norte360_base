(function (window, document) {
    'use strict';

    const ownerColors = {
        'Sr. Lucho': [255, 240, 193],
        'Dr. Wilbor': [255, 255, 255],
        'Sr. Eddy': [230, 235, 246],
        'Sra. Nichi': [249, 219, 238],
        'Sr. Beto': [239, 246, 234]
    };
    const ownerGroups = {
        'Sr. Eddy': ['Sr. Eddy'],
        'Hermanos': ['Sr. Lucho', 'Sr. Beto', 'Dr. Wilbor', 'Sra. Nichi']
    };
    const groupedOwners = new Set(Object.values(ownerGroups).flat());
    const palette = {
        header: [44, 62, 80],
        text: [0, 0, 0],
        border: [130, 144, 158],
        stripe: [245, 249, 253],
        total: [224, 238, 250],
        negative: [180, 35, 24]
    };
    const reconciliationHeaderStyles = {
        Peajes: {fillColor: [191, 191, 191], textColor: palette.text},
        'Banco de la Nación': {fillColor: [91, 155, 213], textColor: [255, 255, 255]}
    };
    const monthFormat = new Intl.DateTimeFormat('es-PE', {month: 'long', year: 'numeric', timeZone: 'UTC'});
    const generatedFormat = new Intl.DateTimeFormat('es-PE', {
        day: '2-digit', month: '2-digit', year: 'numeric',
        hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23', timeZone: 'America/Lima'
    });

    function money(value) {
        return 'S/ ' + Number(value || 0).toLocaleString('es-PE', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function num(value, decimals) {
        return Number(value || 0).toLocaleString('es-PE', {
            minimumFractionDigits: decimals || 0,
            maximumFractionDigits: decimals || 0
        });
    }

    function clean(value, fallback) {
        const text = String(value == null ? '' : value).trim();
        return text || fallback || '-';
    }

    function vehicle(row) {
        const bus = String(row.bus == null ? '' : row.bus).trim();
        const placa = String(row.placa == null ? '' : row.placa).trim();
        if (bus && placa) return `${bus} (${placa})`;
        return bus || placa || '-';
    }

    function setBusy(button, isBusy) {
        if (!button) return;
        if (isBusy) {
            button.dataset.originalHtml = button.innerHTML;
            button.dataset.originalWidth = button.style.width;
            button.style.width = `${button.offsetWidth}px`;
            button.disabled = true;
            button.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Generando';
            return;
        }
        button.disabled = false;
        if (button.dataset.originalHtml) button.innerHTML = button.dataset.originalHtml;
        button.style.width = button.dataset.originalWidth || '';
    }

    function notify(type, message) {
        if (window.N360Loader && typeof window.N360Loader.toast === 'function') {
            window.N360Loader.toast(type, message);
            return;
        }
        alert(message);
    }

    function aggregateByOwner(rows) {
        const map = new Map();
        rows.forEach(row => {
            const key = clean(row.dueno, 'No identificado');
            if (!map.has(key)) {
                map.set(key, {dueno: key, placas: 0, registros: 0, facturas: 0, total: 0, detraccion: 0});
            }
            const item = map.get(key);
            item.placas += 1;
            item.registros += Number(row.registros || 0);
            item.facturas += Number(row.facturas || 0);
            item.total += Number(row.total || 0);
            item.detraccion += Number(row.detraccion || 0);
        });
        return Array.from(map.values()).sort((a, b) => b.total - a.total);
    }

    function aggregateByGroup(rows) {
        return Object.entries(ownerGroups).map(([groupName, owners]) => {
            const filtered = rows.filter(row => owners.includes(clean(row.dueno, '')));
            return filtered.reduce((acc, row) => {
                acc.placas += 1;
                acc.registros += Number(row.registros || 0);
                acc.facturas += Number(row.facturas || 0);
                acc.total += Number(row.total || 0);
                acc.detraccion += Number(row.detraccion || 0);
                return acc;
            }, {grupo: groupName, placas: 0, registros: 0, facturas: 0, total: 0, detraccion: 0});
        }).filter(row => row.placas > 0);
    }

    function isNonMatchingRow(row) {
        return !(Number(row.placa_id) > 0)
            || (clean(row.tipo_vehiculo, 'Sin tipo').toLowerCase() === 'sin tipo'
                && clean(row.dueno, 'No identificado').toLowerCase() === 'no identificado');
    }

    function filterDate(value) {
        const date = clean(value);
        return /^\d{4}-\d{2}-\d{2}$/.test(date) ? date.split('-').reverse().join('-') : date;
    }

    function filtersText(filters) {
        const pieces = [
            `Fecha Inicio: ${filterDate(filters.desde)}`,
            `Fecha Fin: ${filterDate(filters.hasta)}`
        ];
        [['estacion', 'Estación / proceso'], ['usuario', 'Usuario'], ['importacion', 'Importación']].forEach(([key, label]) => {
            if (filters[key] && filters[key] !== 'TODOS') pieces.push(`${label}: ${filters[key]}`);
        });
        if (filters.placa) pieces.push(`Placa: ${filters.placa}`);
        if (filters.factura) pieces.push(`Factura: ${filters.factura}`);
        if (filters.buscar) pieces.push(`Búsqueda: ${filters.buscar}`);
        return pieces.join(' | ');
    }

    function drawReportContext(doc, y, width, config, dateText) {
        const left = 12.7;
        const center = left + width / 2;
        doc.setFont('helvetica', 'normal');
        doc.setFontSize(8);
        doc.setTextColor(...palette.text);
        doc.text(`Generado: ${dateText}`, center, y, {align: 'center'});
        y += 4;
        if (config.proveedor) {
            doc.setFont('helvetica', 'bold');
            const supplierLines = doc.splitTextToSize(`${clean(config.proveedor.nombre)} | RUC: ${clean(config.proveedor.ruc)}`, width);
            doc.text(supplierLines, center, y, {align: 'center'});
            y += supplierLines.length * 3.8;
        }
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(7.6);
        const filterLines = doc.splitTextToSize(`Filtros aplicados: ${filtersText(config.filters || {})}`, width);
        doc.text(filterLines, center, y, {align: 'center'});
        return y + filterLines.length * 3.5 + 3;
    }

    function totals(rows) {
        return rows.reduce((sum, row) => {
            sum.placas += Number(row.placas == null ? 1 : row.placas);
            sum.registros += Number(row.registros || 0);
            sum.total += Number(row.total || 0);
            sum.detraccion += Number(row.detraccion || 0);
            return sum;
        }, {placas: 0, registros: 0, total: 0, detraccion: 0});
    }

    function autoTable(doc, title, head, body, startY, options) {
        const left = 12.7;
        const width = doc.internal.pageSize.getWidth() - 25.4;
        const opts = options || {};
        const baseStyles = {
            font: 'helvetica',
            fontSize: 7.6,
            cellPadding: 1.45,
            fillColor: [255, 255, 255],
            textColor: palette.text,
            lineColor: palette.border,
            lineWidth: 0.14,
            overflow: 'linebreak',
            valign: 'middle'
        };
        const baseHeadStyles = {
            fillColor: palette.header,
            textColor: [255, 255, 255],
            fontStyle: 'bold',
            halign: 'center'
        };
        const tableOptions = Object.assign({
            startY: startY + 6,
            margin: {left: left, right: left, top: 34, bottom: 23},
            tableWidth: width,
            head: [head],
            body: body.length ? body : [head.map(() => '-')],
            showHead: 'everyPage',
            showFoot: 'lastPage',
            pageBreak: body.length <= 8 ? 'avoid' : 'auto',
            rowPageBreak: 'avoid',
            theme: 'grid',
            styles: baseStyles,
            headStyles: baseHeadStyles,
            footStyles: {fillColor: palette.total, textColor: palette.text, fontStyle: 'bold', halign: 'right'},
            alternateRowStyles: {fillColor: palette.stripe},
            willDrawPage: function (data) {
                if (data.pageNumber !== 1) return;
                doc.setFont('helvetica', 'bold');
                doc.setFontSize(10);
                doc.setTextColor(...palette.text);
                doc.text(title, left, data.cursor.y - 4);
            }
        }, opts);
        tableOptions.styles = Object.assign({}, baseStyles, opts.styles || {});
        tableOptions.headStyles = Object.assign({}, baseHeadStyles, opts.headStyles || {});
        tableOptions.alternateRowStyles = Object.assign({}, {fillColor: palette.stripe}, opts.alternateRowStyles || {});

        doc.autoTable(tableOptions);

        return doc.lastAutoTable ? doc.lastAutoTable.finalY + 8 : startY + 16;
    }

    function fillOwnerRow(data) {
        if (data.section !== 'body') return;
        const owner = data.row.raw._owner;
        if (Object.hasOwn(ownerColors, owner)) data.cell.styles.fillColor = ownerColors[owner];
    }

    function reconciliationInterpretation(total, formatSoles) {
        if (total?.diferencia == null) {
            return 'La conciliación del período queda pendiente por falta de estados de cuenta.';
        }
        const difference = Number(total.diferencia);
        const amount = formatSoles(String(total.diferencia).replace(/^-/, ''));
        let interpretation;
        if (difference > 0) {
            interpretation = `Los abonos del banco superan las detracciones en ${amount}.`;
        } else if (difference < 0) {
            interpretation = `Las detracciones superan los abonos del banco en ${amount}.`;
        } else {
            interpretation = `Los abonos del banco y las detracciones coinciden en ${formatSoles(total.detraccion)}.`;
        }
        if (total.cobertura === 'parcial') {
            interpretation += ' El total incluye todas las detracciones del período y los abonos disponibles.';
        }
        return interpretation;
    }

    function drawReconciliation(doc, y, report) {
        const {headers, groups, moneyColumns, explanation, cells, legendTitle, bankLegend} = window.N360PeajesConciliacion;
        const amount = new Intl.NumberFormat('es-PE', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        const formatSoles = value => 'S/ ' + amount.format(value);
        const numericColumns = headers.slice(1).map((_, index) => index + 1);
        const monthlyRows = report.filas.filter(row => row.tipo === 'mes' || row.tipo === 'total');
        const interpretation = reconciliationInterpretation(monthlyRows.find(row => row.tipo === 'total'), formatSoles);
        const groupHead = [{content: 'Mes', rowSpan: 2}, ...groups.map(({label, span}) => ({content: label, colSpan: span}))];
        const columnHeaderStyles = groups.flatMap(({label, span}) => Array(span).fill(reconciliationHeaderStyles[label]));
        const columnHead = headers.slice(1).map((content, index) => {
            const styles = columnHeaderStyles[index];
            return styles ? {content, styles} : content;
        });
        const body = monthlyRows.map(row => {
            const values = cells(row);
            if (row.tipo === 'mes') {
                const month = monthFormat.format(new Date(row.fecha + '-01T00:00:00Z'));
                values[0] = month[0].toLocaleUpperCase('es-PE') + month.slice(1);
            }
            return values.map((value, index) => {
                if (value == null) return index === headers.length - 1 ? 'Pendiente' : '-';
                if (moneyColumns.includes(index)) return formatSoles(value);
                return numericColumns.includes(index) ? num(value) : value;
            });
        });
        bankLegend(report).forEach((line, index) => {
            body.push([
                {content: index === 0 ? legendTitle : '', colSpan: 2,
                    styles: {halign: 'left', fontStyle: 'bold', fillColor: palette.total}},
                {content: line, colSpan: headers.length - 2, styles: {halign: 'left', fillColor: palette.stripe}}
            ]);
        });
        return autoTable(doc, 'Conciliación bancaria por mes', headers, body, y, {
            head: [groupHead, columnHead],
            columnStyles: Object.fromEntries(numericColumns.map(index => [index, {halign: 'right'}])),
            didParseCell: data => {
                const row = monthlyRows[data.row.index];
                if (data.section !== 'body' || !row) return;
                if (row.tipo === 'total') {
                    Object.assign(data.cell.styles, {fontStyle: 'bold', fillColor: palette.total});
                }
                if (data.column.index === headers.length - 1 && Number(row.diferencia) < 0) {
                    data.cell.styles.textColor = palette.negative;
                }
            },
            foot: [
                [{content: 'Importes en soles. ' + explanation + ' Estados incluidos: ' + report.archivos.length,
                    colSpan: headers.length, styles: {halign: 'left', fontStyle: 'normal'}}],
                [{content: interpretation,
                    colSpan: headers.length, styles: {halign: 'left', fontStyle: 'normal'}}]
            ]
        });
    }

    async function exportPdf(config, button) {

        try {
            if (!window.N360PDF || typeof window.N360PDF.createDocument !== 'function') {
                throw new Error('La plantilla PDF estandar no esta cargada.');
            }
            if (!window.jspdf || !window.jspdf.jsPDF || typeof window.jspdf.jsPDF.API.autoTable !== 'function') {
                throw new Error('jsPDF AutoTable no esta cargado.');
            }

            const rows = Array.isArray(config.rows) ? config.rows : [];
            if (!rows.length && !config.conciliacion) {
                notify('warning', 'No hay datos para exportar con los filtros actuales.');
                return;
            }

            setBusy(button, true);
            const pdfConfig = Object.assign({}, config.pdf || {}, {
                orientation: 'portrait',
                useCover: false,
                dateText: generatedFormat.format(new Date()).replace(',', ''),
                title: (config.pdf && config.pdf.title) || 'RESUMEN DE PEAJES POR PLACA',
                secondTitle: (config.pdf && config.pdf.secondTitle) || 'Facturas y detraccion por unidad'
            });

            const doc = await window.N360PDF.createDocument(Object.assign({}, pdfConfig, {
                content: function (pdf) {
                    const W = pdf.internal.pageSize.getWidth();
                    let y = drawReportContext(pdf, 30.5, W - 25.4, config, pdfConfig.dateText);
                    const identified = [];
                    const missing = [];
                    for (const row of rows) {
                        (isNonMatchingRow(row) ? missing : identified).push(row);
                    }
                    const mainTotals = totals(rows);
                    const missingTotals = totals(missing);
                    const missingLabel = 'Placas no coincidentes';

                    const mainBody = identified.map(row => ({
                        _owner: clean(row.dueno, 'No identificado'),
                        0: clean(row.tipo_vehiculo, 'Sin tipo'),
                        1: clean(row.dueno, 'No identificado'),
                        2: vehicle(row),
                        3: num(row.registros),
                        4: money(row.total),
                        5: money(row.detraccion)
                    }));
                    if (missing.length) {
                        mainBody.push([
                            {content: missingLabel, colSpan: 3, styles: {fontStyle: 'bold'}},
                            num(missingTotals.registros), money(missingTotals.total), money(missingTotals.detraccion)
                        ]);
                    } else if (!mainBody.length) {
                        mainBody.push([{content: 'Sin placas identificadas para los filtros aplicados.', colSpan: 6,
                            styles: {halign: 'center'}}]);
                    }

                    y = autoTable(pdf, 'Facturas y detracciones por placa', [
                        'Tipo', 'Dueño', 'Placa / bus', 'Registros', 'Total', 'Detracción'
                    ], mainBody, y, {
                        columns: [
                            {dataKey: 0}, {dataKey: 1}, {dataKey: 2}, {dataKey: 3},
                            {dataKey: 4}, {dataKey: 5}
                        ],
                        columnStyles: {
                            0: {cellWidth: 30},
                            1: {cellWidth: 33},
                            2: {cellWidth: 54},
                            3: {cellWidth: 15, halign: 'right'},
                            4: {cellWidth: 27, halign: 'right'},
                            5: {cellWidth: W - 25.4 - 159, halign: 'right'}
                        },
                        foot: [[{content: 'TOTAL GENERAL', colSpan: 3, styles: {halign: 'left'}}, num(mainTotals.registros),
                            money(mainTotals.total), money(mainTotals.detraccion)]],
                        didParseCell: fillOwnerRow
                    });

                    if (config.conciliacion) y = drawReconciliation(pdf, y, config.conciliacion);

                    const owners = aggregateByOwner(identified);
                    if (missing.length) owners.push({dueno: missingLabel, ...missingTotals});
                    const ownerTotals = totals(owners);
                    if (owners.length) y = autoTable(pdf, 'Resumen por dueño', [
                        'Dueño', 'Placas', 'Registros', 'Total', 'Detracción'
                    ], owners.map(row => ({
                        _owner: row.dueno,
                        0: row.dueno,
                        1: num(row.placas),
                        2: num(row.registros),
                        3: money(row.total),
                        4: money(row.detraccion)
                    })), y, {
                        columnStyles: {
                            1: {halign: 'right'},
                            2: {halign: 'right'},
                            3: {halign: 'right'},
                            4: {halign: 'right'}
                        },
                        foot: [[{content: 'TOTAL DUEÑOS', styles: {halign: 'left'}}, num(ownerTotals.placas), num(ownerTotals.registros),
                            money(ownerTotals.total), money(ownerTotals.detraccion)]],
                        didParseCell: fillOwnerRow
                    });

                    const groups = aggregateByGroup(identified);
                    const ungrouped = identified.filter(row => !groupedOwners.has(clean(row.dueno, '')));
                    if (ungrouped.length) groups.push({grupo: 'Sin grupo operativo', ...totals(ungrouped)});
                    if (missing.length) groups.push({grupo: missingLabel, ...missingTotals});
                    const groupTotals = totals(groups);
                    if (groups.length) y = autoTable(pdf, 'Resumen por grupo operativo', [
                        'Grupo', 'Placas', 'Registros', 'Total', 'Detracción'
                    ], groups.map(row => [
                        row.grupo,
                        num(row.placas),
                        num(row.registros),
                        money(row.total),
                        money(row.detraccion)
                    ]), y, {
                        columnStyles: {
                            1: {halign: 'right'},
                            2: {halign: 'right'},
                            3: {halign: 'right'},
                            4: {halign: 'right'}
                        },
                        foot: [[{content: 'TOTAL GRUPOS', styles: {halign: 'left'}}, num(groupTotals.placas), num(groupTotals.registros),
                            money(groupTotals.total), money(groupTotals.detraccion)]]
                    });

                    if (missing.length) {
                        y = autoTable(pdf, 'Placas no coincidentes con maestro de flota', [
                            'Placa', 'Registros', 'Total', 'Detracción'
                        ], missing.map(row => [
                            clean(row.placa),
                            num(row.registros),
                            money(row.total),
                            money(row.detraccion)
                        ]), y, {
                            columnStyles: {1: {halign: 'right'}, 2: {halign: 'right'}, 3: {halign: 'right'}},
                            foot: [[{content: 'TOTAL NO COINCIDENTES', styles: {halign: 'left'}}, num(missingTotals.registros),
                                money(missingTotals.total), money(missingTotals.detraccion)]]
                        });
                    }
                }
            }));

            doc.save(pdfConfig.fileName || `peajes_resumen_placas_${Date.now()}.pdf`);
        } catch (error) {
            notify('danger', error.message || 'No se pudo generar el PDF.');
        } finally {
            setBusy(button, false);
        }
    }

    window.N360PeajesPDF = {export: exportPdf,
        summaries: function (rows) { return {duenos: aggregateByOwner(rows), grupos: aggregateByGroup(rows)}; }};
})(window, document);
