(function (window, document) {
    'use strict';

    const columns = [
        ['clm_pje_id', 'ID', 12, 'integer'],
        ['fecha', 'Fecha', 14, 'date'],
        ['factura', 'Factura', 18],
        ['serie', 'Serie', 12],
        ['numero', 'Número', 16],
        ['placa', 'Placa', 14],
        ['bus', 'Bus', 12],
        ['tipo_vehiculo', 'Tipo', 17],
        ['dueno', 'Dueño', 22],
        ['estacion', 'Estación', 25],
        ['glosa', 'Glosa', 44],
        ['moneda', 'Moneda', 12],
        ['base', 'Base', 16, 'money'],
        ['importe', 'Importe', 16, 'money'],
        ['igv', 'IGV', 16, 'money'],
        ['tsd', 'TSD', 16, 'money'],
        ['detraccion', 'Detracción', 16, 'money'],
        ['total', 'Total', 16, 'money'],
        ['clasificacion', 'Clasificación', 18],
        ['grupo', 'Grupo', 18],
        ['usuario', 'Usuario', 18],
        ['fecha_importacion', 'Fecha de importación', 21, 'date'],
        ['cod_importacion', 'Código de importación', 22],
        ['anio', 'Año', 10, 'integer'],
        ['mes', 'Mes', 13],
        ['ruta_doc', 'Ruta del documento', 38]
    ];
    const sheetRowLimit = 1048576;
    const cellTextLimit = 32767;
    const batchSize = 512;
    const moneyFormat = '"S/ "#,##0.00';
    const incompleteMessage = 'La descarga del detalle se interrumpió. Vuelve a intentar.';

    function excelCell(value, format) {
        if (value == null) return null;
        const text = String(value);
        if ((format === 'money' || format === 'decimal')
            && /^-?\d+(?:\.\d+)?$/.test(text) && text.replace(/[-.]/g, '').length <= 15) {
            return {t: 'n', v: Number(text), z: format === 'money' ? moneyFormat : '0.00'};
        }
        if (format === 'integer' && /^-?\d{1,15}$/.test(text)) return Number(text);
        if (format === 'date' && /^\d{4}-\d{2}-\d{2}$/.test(text)) {
            const serial = Date.parse(text + 'T00:00:00Z') / 86400000 + 25569;
            if (serial >= 2) return {t: 'n', v: serial < 61 ? serial - 1 : serial, z: 'dd/mm/yyyy'};
        }
        return text;
    }

    async function load(filters, {databaseFormat = false} = {}) {
        if (!window.XLSX) throw new Error('No se cargó el generador de Excel. Recarga la página.');
        const url = new URL('detalle_excel.php', window.location.href);
        url.search = new URLSearchParams(filters);
        if (databaseFormat) url.searchParams.set('formato', 'bd');
        const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store'});
        if (!response.ok) {
            const result = await response.json().catch(() => null);
            throw new Error(result?.error || 'No se pudo consultar el detalle de Peajes.');
        }
        if (!response.body) throw new Error(incompleteMessage);

        const xlsx = window.XLSX.utils;
        const sheets = [];
        const headerRow = databaseFormat ? 1 : 0;
        let exportColumns = columns;
        let sheet;
        let nextRow;
        let batch = [];
        let received = 0;
        let sourceColumns;
        let sourceWidth;
        let finished = false;

        function addSheet() {
            const headings = exportColumns.map(([, label]) => label);
            const rows = databaseFormat ? [exportColumns.map(([name]) => name), headings] : [headings];
            sheet = xlsx.aoa_to_sheet(rows, {dense: true});
            sheet['!cols'] = exportColumns.map(([, , wch]) => ({wch}));
            sheets.push(sheet);
            nextRow = rows.length;
        }

        function writeBatch() {
            if (!batch.length) return;
            xlsx.sheet_add_aoa(sheet, batch, {origin: nextRow});
            nextRow += batch.length;
            batch = [];
        }

        function readLine(line) {
            if (!line.trim()) return;
            let item;
            try {
                item = JSON.parse(line);
            } catch {
                throw new Error(incompleteMessage);
            }
            if (item?.error) throw new Error(item.error);
            if (finished) throw new Error(incompleteMessage);
            if (!sourceColumns) {
                if (!Array.isArray(item?.columns)) throw new Error(incompleteMessage);
                sourceWidth = item.columns.length;
                if (databaseFormat) {
                    if (!Array.isArray(item.databaseHeaders) || item.databaseHeaders.length !== sourceWidth) {
                        throw new Error('El detalle de Peajes llegó con columnas incompletas.');
                    }
                    exportColumns = item.columns.map((name, index) => {
                        const [label, format] = item.databaseHeaders[index];
                        const width = Math.max(14, name.length + 2, label.length + 2);
                        return [name, label, width, format];
                    });
                    sourceColumns = item.columns.map((_, index) => index);
                } else {
                    sourceColumns = columns.map(([key]) => item.columns.indexOf(key));
                    if (sourceColumns.includes(-1)) throw new Error('El detalle de Peajes llegó con columnas incompletas.');
                }
                addSheet();
                return;
            }
            if (Array.isArray(item)) {
                if (item.length !== sourceWidth) throw new Error(incompleteMessage);
                if (nextRow === sheetRowLimit) addSheet();
                batch.push(exportColumns.map(([name, , , format], index) => {
                    const value = item[sourceColumns[index]];
                    if (databaseFormat && typeof value === 'string' && value.length > cellTextLimit) {
                        throw new Error(`El campo ${name} del registro ${item[0]} supera el límite de texto de una celda de Excel.`);
                    }
                    return excelCell(value, format);
                }));
                received++;
                if (batch.length === batchSize || nextRow + batch.length === sheetRowLimit) writeBatch();
                return;
            }
            if (item?.end !== received) throw new Error(incompleteMessage);
            finished = true;
        }

        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let remaining = '';
        try {
            while (true) {
                const {done, value} = await reader.read();
                if (done) break;
                const lines = (remaining + decoder.decode(value, {stream: true})).split('\n');
                remaining = lines.pop();
                for (const line of lines) readLine(line);
            }
            readLine(remaining + decoder.decode());
            if (!finished) throw new Error(incompleteMessage);
            writeBatch();
        } finally {
            await reader.cancel().catch(() => {});
            reader.releaseLock();
        }
        for (const detail of sheets) {
            const range = xlsx.decode_range(detail['!ref']);
            range.s.r = headerRow;
            detail['!autofilter'] = {ref: xlsx.encode_range(range)};
        }
        return sheets;
    }

    function append(workbook, sheets, sheetName = 'Detalle de peajes') {
        sheets.forEach((sheet, index) => {
            const name = index === 0 ? sheetName : `${sheetName} ${index + 1}`;
            window.XLSX.utils.book_append_sheet(workbook, sheet, name);
        });
    }

    window.N360PeajesDetalleExcel = {load, append};

    const button = document.querySelector('[data-pje-index-excel]');
    const filtersNode = document.querySelector('[data-pje-index-filters]');
    const databaseCheckbox = document.querySelector('[data-pje-excel-bd]');
    if (!button || !filtersNode) return;
    button.addEventListener('click', async () => {
        if (button.disabled) return;
        const databaseFormat = Boolean(databaseCheckbox?.checked);
        const original = button.innerHTML;
        button.disabled = true;
        if (databaseCheckbox) databaseCheckbox.disabled = true;
        button.textContent = 'Generando Excel';
        try {
            const filters = JSON.parse(filtersNode.textContent);
            const sheets = await load(filters, {databaseFormat});
            const workbook = window.XLSX.utils.book_new();
            const filePrefix = databaseFormat ? 'tb_peajes' : 'peajes_detalle';
            append(workbook, sheets, databaseFormat ? 'tb_peajes' : 'Detalle de peajes');
            window.XLSX.writeFile(workbook, `${filePrefix}_${filters.desde}_${filters.hasta}.xlsx`, {compression: true});
        } catch (error) {
            if (typeof window.N360Loader?.toast === 'function') {
                window.N360Loader.toast('danger', error.message);
            } else {
                window.alert(error.message);
            }
        } finally {
            button.disabled = false;
            if (databaseCheckbox) databaseCheckbox.disabled = false;
            button.innerHTML = original;
        }
    });
})(window, document);
