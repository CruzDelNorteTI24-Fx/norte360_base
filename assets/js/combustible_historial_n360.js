(function () {
    const normalize = (value) => String(value || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
    const report = window.N360_COMBUSTIBLE_REPORT || {};
    const rows = Array.from(document.querySelectorAll('[data-combustible-row]'));
    const searchInput = document.querySelector('[data-combustible-search]');
    const countNode = document.querySelector('[data-combustible-visible-count]');
    const pillNode = document.querySelector('[data-combustible-visible-pill]');
    const table = document.querySelector('[data-combustible-table]');
    const hideAdditionalPrice = document.querySelector('[data-comb-hide-additional-price]');
    const showOwners = document.querySelector('[data-comb-show-owners]');
    const showClassification = document.querySelector('[data-comb-show-classification]');

    const visibleRows = () => rows.filter((row) => row.style.display !== 'none');
    const clean = (value) => String(value || '').replace(/\s+/g, ' ').trim();
    const limit = (value, size) => {
        const text = clean(value);
        return text.length > size ? `${text.slice(0, size - 1)}...` : text;
    };

    const datePanel = document.querySelector('[data-comb-date-filters]');
    const dateComparison = datePanel?.querySelector('[data-comb-date-compare]');
    const datePending = datePanel?.querySelector('[data-comb-date-pending]');
    const dateReset = datePanel?.querySelector('[data-comb-date-reset]');
    const emptyRow = table?.querySelector('[data-combustible-empty]');
    const emptyMessage = emptyRow?.cells[0].textContent;
    const emissionRange = document.querySelector('input[name="desde_emision"]')?.defaultValue
        || document.querySelector('input[name="hasta_emision"]')?.defaultValue;
    const matchesDates = (row, comparison, pending) => {
        const { fechaEmision: emision, horaEmision: hora, diaRegistro: registro, diaObservacion: obs } = row.dataset;
        if (pending === 'fecha' && emision) return false;
        if (pending === 'hora' && (!emision || hora)) return false;
        switch (comparison) {
            case 'diferencias': return row.hasAttribute('data-comb-date-diff');
            case 'emision_registro': return emision && registro && emision !== registro;
            case 'obs_registro': return obs && registro && obs !== registro;
            case 'obs_emision': return obs && emision && obs !== emision;
            case 'coinciden': return obs && obs === registro && obs === emision;
            case 'sin_obs': return !obs && !row.hasAttribute('data-varias-fechas');
            case 'varias_obs': return row.hasAttribute('data-varias-fechas');
            default: return true;
        }
    };

    const reportFilters = () => {
        const filters = [...(report.filters || [])];
        if (dateComparison?.value) {
            filters.push('Fechas: ' + dateComparison.selectedOptions[0].textContent.replace(' ≠ ', ' distinta de '));
        }
        if (datePending?.value) filters.push(datePending.selectedOptions[0].textContent);
        return filters.filter(Boolean);
    };

    const kpis = document.querySelectorAll('[data-comb-kpi]');
    const qtyFormat = new Intl.NumberFormat('es-PE', { maximumFractionDigits: 4 });
    const moneyFormat = new Intl.NumberFormat('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const updateTotals = (visible) => {
        const totals = { entradas: 0, salidas: 0, monto_entradas: 0 };
        visible.forEach(({ dataset }) => {
            if (dataset.tipo === 'ENTRADA') {
                totals.entradas += Number(dataset.cantidad);
                totals.monto_entradas += Number(dataset.monto);
            } else if (dataset.tipo === 'SALIDA') {
                totals.salidas += Number(dataset.cantidad);
            }
        });
        totals.balance = Number((totals.entradas - totals.salidas).toFixed(4)) || 0;
        kpis.forEach(node => {
            const key = node.dataset.combKpi;
            node.textContent = key === 'monto_entradas'
                ? 'S/ ' + moneyFormat.format(totals[key]) : qtyFormat.format(totals[key]);
        });
    };

    const diffCount = document.querySelector('[data-comb-date-count]');
    const missingObservationDate = row => row.hasAttribute('data-varias-fechas')
        ? 'Varias fechas en observación' : 'Sin fecha en observación';
    const updateDateCheck = (row) => {
        const check = row.querySelector('[data-comb-date-check]');
        if (!check) return;
        const { diaRegistro: registro, fechaEmision: emision, diaObservacion: obs } = row.dataset;
        const sinObs = missingObservationDate(row);
        const dias = new Set([registro, emision, obs].filter(Boolean));
        row.toggleAttribute('data-comb-date-diff', dias.size > 1);
        check.title = [
            'Registro ' + (registro ? fechaResumen(registro) : 'sin fecha'),
            'Emisión ' + (emision ? fechaResumen(emision) : 'sin fecha'),
            obs ? 'Observación ' + fechaResumen(obs) : sinObs
        ].join(' · ');
        check.replaceChildren();
        const badge = (text, state) => {
            const span = document.createElement('span');
            span.className = 'comb-date-' + state;
            span.textContent = text;
            check.append(span);
        };
        if (obs && obs === registro && obs === emision) {
            badge('Las tres fechas coinciden', 'equal');
        } else if (obs) {
            badge('Obs. ' + fechaResumen(obs), 'day');
            const compare = (day, name) => {
                if (!day) badge('Sin ' + name, 'missing');
                else if (day === obs) badge('= ' + name, 'equal');
                else badge('≠ ' + name, 'diff');
            };
            compare(registro, 'registro');
            compare(emision, 'emisión');
        } else {
            badge(sinObs, 'missing');
            if (!registro || !emision) badge(!emision ? 'Sin emisión' : 'Sin registro', 'missing');
            else if (registro === emision) badge('Emisión = registro', 'equal');
            else badge('Emisión ≠ registro', 'diff');
        }
    };

    const updateCount = () => {
        const visible = visibleRows();
        const count = visible.length;
        if (emptyRow) {
            emptyRow.hidden = count > 0;
            if (!count) {
                emptyRow.cells[0].textContent = datePending?.value === 'fecha' && emissionRange
                    ? 'El rango de emisión excluye movimientos sin fecha. Deja en blanco Emisión desde y Emisión hasta y pulsa Filtrar para cargarlos.'
                    : emptyMessage;
            }
        }
        if (datePanel) updateTotals(visible);
        if (diffCount) {
            const differences = visible.filter(row => row.hasAttribute('data-comb-date-diff')).length;
            diffCount.textContent = differences.toLocaleString('es-PE') + ' con diferencias de fecha';
            diffCount.hidden = differences === 0;
        }
        const formatted = new Intl.NumberFormat('es-PE').format(count);
        if (countNode) countNode.textContent = formatted;
        if (pillNode) pillNode.textContent = `${formatted} registros`;
    };

    const applySearch = () => {
        const needle = normalize(searchInput ? searchInput.value : '');
        const comparison = dateComparison?.value;
        const pending = datePending?.value;
        if (dateReset) dateReset.disabled = !comparison && !pending;
        rows.forEach(row => {
            const found = !needle || normalize(row.dataset.search || row.textContent).includes(needle);
            const matches = (!comparison && !pending) || matchesDates(row, comparison, pending);
            row.style.display = found && matches ? '' : 'none';
        });
        updateCount();
    };

    const applyAdditionalPriceVisibility = () => {
        table?.querySelectorAll('[data-comb-additional-price]').forEach((part) => {
            part.hidden = Boolean(hideAdditionalPrice?.checked);
        });
    };

    const applyOptionalColumnsVisibility = () => {
        const show = Boolean(showOwners?.checked);
        table?.querySelectorAll('[data-comb-owner-column]').forEach((cell) => {
            cell.hidden = !show;
        });
        table?.classList.toggle('comb-table--owners', show);
        const classificationVisible = Boolean(showClassification?.checked);
        table?.querySelectorAll('[data-comb-classification-column]').forEach((cell) => {
            cell.hidden = !classificationVisible;
        });
        table?.classList.toggle('comb-table--classification', classificationVisible);
        const emptyCell = table?.querySelector('[data-combustible-empty] td');
        if (emptyCell) emptyCell.colSpan = table.querySelectorAll('thead th:not([hidden])').length;
    };

    const getCellExportText = (cell) => {
        cell = cell.querySelector('[data-comb-obs-text]') || cell;
        if (cell.dataset.combExportText) return clean(cell.dataset.combExportText);
        if (!cell.querySelector('[data-comb-additional-price][hidden]')) return clean(cell.textContent);
        const copy = cell.cloneNode(true);
        copy.querySelectorAll('[data-comb-additional-price][hidden]').forEach((part) => part.remove());
        return clean(copy.textContent) || '-';
    };

    const dateCheckHeaders = report.includeDateChecks === true && datePanel
        ? ['Fecha en observación', 'Obs. vs. registro', 'Obs. vs. emisión', 'Emisión vs. registro'] : [];

    const compareExcelDays = (first, second, missing) => {
        if (!first || !second) return missing;
        const equal = first === second;
        return {
            t: 's', v: equal ? 'Coincide' : 'Difiere',
            z: equal ? 'General;General;General;[Color10]@' : 'General;General;General;[Color46]@'
        };
    };

    // Usar los días validados de la fila, también después de guardar una emisión.
    const dateCheckValues = (row) => {
        if (!dateCheckHeaders.length) return [];
        const { diaObservacion: obs, diaRegistro: registro, fechaEmision: emision } = row.dataset;
        const date = !obs ? missingObservationDate(row) : obs < '1900-03-01'
            ? fechaResumen(obs) : { t: 'd', v: new Date(obs + 'T00:00:00'), z: 'dd/mm/yyyy' };
        return [
            date,
            compareExcelDays(obs, registro, obs ? 'Sin registro' : 'No comparable'),
            compareExcelDays(obs, emision, obs ? 'Sin emisión' : 'No comparable'),
            compareExcelDays(emision, registro, emision ? 'Sin registro' : 'Sin emisión')
        ];
    };

    const getTablePayload = (selectedRows = visibleRows()) => {
        if (!table) return { head: [], body: [], columns: [] };
        const headers = Array.from(table.querySelectorAll('thead th'));
        const columns = headers.flatMap((th, index) => th.hidden ? [] : [index]);
        const head = columns.map((index) => clean(headers[index].textContent));
        const body = selectedRows.map((row) => columns.map((index) => getCellExportText(row.children[index])));
        return { head, body, columns };
    };

    const getPdfRows = (payload) => payload.body.map((row) => row.map((cell, index) => {
        const column = payload.columns[index];
        if (column === 4) return limit(cell, 86);
        if (column === 5) return limit(cell, 110);
        if (column === 13) return limit(cell, 160);
        return cell || '-';
    }));

    const toast = (message, type = 'info') => {
        if (window.N360Loader && typeof window.N360Loader.toast === 'function') {
            window.N360Loader.toast(message, type);
            return;
        }
        console[type === 'danger' ? 'error' : 'log'](message);
    };

    const initEmissionEditor = () => {
        const dialog = document.querySelector('[data-comb-emision-dialog]');
        if (!dialog) return;
        const form = dialog.querySelector('[data-comb-emision-form]');
        const dateInput = form.elements.namedItem('fecha_emision');
        const timeInput = form.elements.namedItem('hora_emision');
        const idInput = form.elements.namedItem('id_mov');
        const movement = dialog.querySelector('[data-comb-emision-movement]');
        const message = dialog.querySelector('[data-comb-emision-message]');
        const optionalTime = dialog.querySelector('[data-comb-emision-time-optional]');
        const submitLabel = dialog.querySelector('[data-comb-emision-submit]');
        const buttons = Array.from(form.querySelectorAll('button'));
        let sourceButton = null;
        let saving = false;

        document.querySelectorAll('[data-comb-emision-add]').forEach((button) => {
            button.addEventListener('click', () => {
                if (saving || dialog.open) return;
                sourceButton = button;
                idInput.value = button.dataset.movementId;
                dateInput.value = button.closest('[data-combustible-row]').dataset.fechaEmision;
                const timeOnly = dateInput.value !== '';
                dateInput.readOnly = timeOnly;
                if (timeInput) {
                    timeInput.value = '';
                    timeInput.required = timeOnly;
                    optionalTime.hidden = timeOnly;
                }
                submitLabel.textContent = timeOnly ? 'Guardar hora' : (timeInput ? 'Guardar emisión' : 'Guardar fecha');
                movement.textContent = 'Movimiento #' + idInput.value;
                message.textContent = '';
                dialog.showModal();
                (timeOnly ? timeInput : dateInput).focus();
            });
        });
        dialog.querySelectorAll('[data-comb-emision-cancel]').forEach((button) => {
            button.addEventListener('click', () => {
                if (!saving) dialog.close();
            });
        });
        dialog.addEventListener('cancel', (event) => {
            if (saving) event.preventDefault();
        });
        dialog.addEventListener('close', () => {
            if (sourceButton?.isConnected) sourceButton.focus({ preventScroll: true });
        });
        const saveEmission = async (button, date, time, status) => {
            const cell = button.closest('td');
            const row = button.closest('[data-combustible-row]');
            const id = button.dataset.movementId;
            const fromDialog = dialog.open;
            const timeOnly = fromDialog && dateInput.readOnly;
            const busyTarget = fromDialog ? form : cell;
            const controls = fromDialog ? [...buttons, dateInput, ...(timeInput ? [timeInput] : [])] : cell.querySelectorAll('button');
            const payload = new FormData(form);
            payload.set('action', timeOnly ? 'guardar_hora_emision' : 'guardar_fecha_emision');
            payload.set('id_mov', id);
            payload.set('fecha_emision', date);
            payload.set('hora_emision', time);
            saving = true;
            status.textContent = '';
            busyTarget.setAttribute('aria-busy', 'true');
            controls.forEach((control) => { control.disabled = true; });
            try {
                const response = await fetch(form.getAttribute('action'), {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    body: payload
                });
                const data = await response.json();
                if (!response.ok || !data?.ok) {
                    throw new Error(data?.message || 'No se pudo guardar la emisión.');
                }
                if (String(data.id_mov) !== id || !/^\d{2}\/\d{2}\/\d{4}(?: \d{2}:\d{2})?$/.test(data.emision_display)
                    || !/^\d{4}-\d{2}-\d{2}$/.test(data.fecha_emision)) {
                    throw new Error('No se pudo confirmar la emisión guardada. Actualiza el historial.');
                }
                const addButton = cell.querySelector('[data-comb-emision-add]');
                const [dateDisplay, timeDisplay] = data.emision_display.split(' ');
                cell.textContent = dateDisplay;
                if (timeDisplay) {
                    const timeLabel = document.createElement('span');
                    timeLabel.className = 'comb-emision-time';
                    timeLabel.textContent = timeDisplay;
                    cell.append(' ', timeLabel);
                }
                if (timeInput && data.hora_emision === null && addButton) {
                    addButton.classList.add('comb-emision-add--hour');
                    addButton.querySelector('i').className = 'bi bi-clock';
                    addButton.querySelector('span').textContent = 'Agregar hora';
                    addButton.setAttribute('aria-label', 'Agregar hora de emisión al movimiento ' + id);
                    cell.append(addButton);
                }
                cell.dataset.combExportText = data.emision_display;
                row.dataset.fechaEmision = data.fecha_emision;
                row.dataset.horaEmision = timeDisplay || '';
                updateDateCheck(row);
                row.dataset.search = (row.dataset.search || '') + ' ' + data.fecha_emision + ' ' + data.emision_display;
                applySearch();
                if (fromDialog) dialog.close();
                cell.tabIndex = -1;
                cell.focus({ preventScroll: true });
                toast(timeOnly ? 'Hora de emisión guardada.' : 'Emisión guardada.', 'success');
            } catch (error) {
                status.textContent = error instanceof SyntaxError
                    ? 'No se pudo confirmar el guardado. Actualiza el historial antes de reintentar.'
                    : (error.message || 'No se pudo guardar la emisión.');
            } finally {
                saving = false;
                busyTarget.removeAttribute('aria-busy');
                controls.forEach((control) => { control.disabled = false; });
            }
        };
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            if (saving || !sourceButton || !form.reportValidity()) return;
            saveEmission(sourceButton, dateInput.value, timeInput?.value || '', message);
        });
        document.querySelectorAll('[data-comb-emision-suggest]').forEach((button) => {
            button.addEventListener('click', () => {
                if (saving || dialog.open) return;
                const status = button.closest('td').querySelector('[data-comb-emision-suggestion-message]');
                saveEmission(button, button.dataset.combEmisionSuggest, '', status);
            });
        });
    };

    const drawFilters = (doc, left, top, width, filters) => {
        doc.setFillColor(245, 248, 251);
        doc.setDrawColor(214, 226, 239);
        doc.roundedRect(left, top, width, 18, 2, 2, 'FD');
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(8.2);
        doc.setTextColor(18, 42, 64);
        doc.text('Filtros aplicados', left + 4, top + 5.8);

        doc.setFont('helvetica', 'normal');
        doc.setFontSize(7.1);
        doc.setTextColor(71, 85, 105);
        const lines = doc.splitTextToSize(filters || '-', width - 8);
        doc.text(lines.slice(0, 2), left + 4, top + 10.5);
    };

    const tipoResumen = { ENTRADA: 'Entrada', SALIDA: 'Salida' };
    const verdePdf = [8, 118, 79];
    const rojoPdf = [184, 50, 39];
    const negroPdf = [0, 0, 0];
    const coloresEtiquetasPdf = new Map([
        ['Entrada', verdePdf], ['Salida', rojoPdf], ['CORRECTO', verdePdf], ['DEVOLUCIÓN', rojoPdf]
    ]);
    const patronObservacionPdf = /((?<![\p{L}\p{N}_])(?:DEVOLUCI[OÓ]N|VDC-[0-9]+)(?![\p{L}\p{N}_]))/iu;
    // El catálogo completo mantiene la misma identidad en ambos kardex, incluso al filtrar.
    const coloresProducto = new Map();
    const prepararColoresProducto = () => {
        const fijos = new Map([
            ['CM0190', ['Diésel', [47, 143, 205]]],
            ['CM0380', ['Merma', [213, 144, 28]]],
            ['CM0381', ['Urea', [146, 103, 202]]]
        ]);
        const opciones = Array.from(document.querySelectorAll('option[data-comb-codigo]'))
            .sort((a, b) => Number(a.value) - Number(b.value));
        // Reservamos los tres tonos fijos y dividimos el mayor espacio libre para cada color nuevo.
        const primeros = [171, 330, 82];
        const tonos = [38, 204, 267, ...primeros].sort((a, b) => a - b);
        tonos.push(tonos[0] + 360);
        const siguienteTono = () => {
            if (primeros.length) return primeros.shift();
            let fin = 1;
            for (let i = 2; i < tonos.length; i++) {
                if (tonos[i] - tonos[i - 1] > tonos[fin] - tonos[fin - 1]) fin = i;
            }
            const tono = (tonos[fin - 1] + tonos[fin]) / 2;
            tonos.splice(fin, 0, tono);
            return tono;
        };
        for (const opcion of opciones) {
            const codigo = opcion.dataset.combCodigo.toUpperCase();
            let [nombre, acento] = fijos.get(codigo) || [codigo || `Producto #${opcion.value}`];
            if (!acento) {
                const tono = siguienteTono();
                acento = [0, 120, 240].map(fase => Math.round(118 + 82 * Math.cos((tono - fase) * Math.PI / 180)));
            }
            const fondo = acento.map(canal => Math.round(255 + (canal - 255) * .15));
            coloresProducto.set(opcion.value, { nombre, fondo });
        }
    };
    const colorProducto = mov => coloresProducto.get(mov.productoId) || {
        nombre: mov.producto, fondo: [232, 238, 244]
    };
    const marcarProducto = (nodo, mov) => {
        const { fondo } = colorProducto(mov);
        nodo.style.setProperty('--comb-fondo', `rgb(${fondo})`);
    };

    const unidadesGalon = new Set(['gln', 'gal', 'galon', 'galones']);
    const esUnidadGalon = (unidad) => unidadesGalon.has(normalize(unidad).replace(/\.$/, ''));
    const formatoCantidad = new Intl.NumberFormat('es-PE', { minimumFractionDigits: 3, maximumFractionDigits: 3 });
    const formatoImporte = new Intl.NumberFormat('es-PE', { minimumFractionDigits: 4, maximumFractionDigits: 4 });
    const formatoSoles = new Intl.NumberFormat('es-PE', { style: 'currency', currency: 'PEN', currencyDisplay: 'narrowSymbol' });
    const formatoMovimientos = new Intl.NumberFormat('es-PE');
    const formatoMes = new Intl.DateTimeFormat('es-PE', { month: 'long', year: 'numeric', timeZone: 'UTC' });
    const fechaResumen = (iso) => iso ? iso.split('-').reverse().join('/') : 'Sin emisión';
    const textoMovimientos = (cantidad) => `${formatoMovimientos.format(cantidad)} ${cantidad === 1 ? 'movimiento' : 'movimientos'}`;
    const totalesResumen = (grupo, formatoMonto = formatoImporte) => [
        formatoCantidad.format(grupo.cantidad / 1000),
        formatoMonto.format(grupo.monto / 10000)
    ];

    const filasVisiblesHistorial = () => Array.from(table?.querySelectorAll('tbody tr[data-combustible-row]') || [])
        .filter((row) => !row.hidden
            && row.getClientRects().length > 0
            && window.getComputedStyle(row).visibility === 'visible');

    const patronFactura = /(?<![\p{L}\p{N}_])F[0-9]{3}-[0-9]{7,8}(?![\p{L}\p{N}_])/iu;
    const movimientosResumen = (porDuenos) => filasVisiblesHistorial()
        .filter((row) => Object.hasOwn(tipoResumen, row.dataset.tipo))
        .map((row) => {
            const { tipo, fechaEmision, productoId, cantidad, monto } = row.dataset;
            const cells = row.children;
            const observacion = getCellExportText(cells[13]);
            const categoria = clean(row.querySelector('[data-comb-classification-column]')?.textContent) || 'Sin clasificación';
            const dueno = porDuenos ? clean(row.querySelector('[data-comb-owner-column]')?.textContent) : '';
            return {
                id: Number(cells[0].textContent),
                tipo,
                fechaEmision,
                emision: getCellExportText(cells[12]),
                registro: getCellExportText(cells[1]),
                registroIso: row.dataset.fechaRegistro,
                productoId,
                producto: clean(cells[5].textContent),
                clasificacion: categoria,
                factura: tipo === 'ENTRADA' ? observacion.match(patronFactura)?.[0].toUpperCase() : null,
                unidad: clean(cells[6].textContent),
                nota: getCellExportText(cells[3]),
                grifoId: row.dataset.grifoId,
                grifo: clean(cells[4].textContent),
                placa: clean(cells[7].textContent),
                dueno: dueno === '—' || dueno === '-' ? '' : dueno,
                observacion,
                dateChecks: dateCheckValues(row),
                numeroMovimientos: 1,
                // Los enteros conservan los decimales de las columnas MySQL al sumar.
                cantidad: Math.round(Number(cantidad) * 1000),
                monto: Math.round(Number(monto) * 10000)
            };
        });

    const compararProductoTipo = (a, b) => a.producto.localeCompare(b.producto, 'es-PE')
        || Number(a.productoId) - Number(b.productoId) || a.tipo.localeCompare(b.tipo);

    const acumularTotales = (destino, origen) => {
        destino.numeroMovimientos += origen.numeroMovimientos;
        destino.cantidad += origen.cantidad;
        destino.monto += origen.monto;
    };

    const filasConsolidadoDuenos = (movimientos, porClasificacion) => {
        const totales = new Map();
        for (const { dueno, clasificacion, unidad, numeroMovimientos, cantidad, monto } of movimientos) {
            if (!totales.has(dueno)) {
                totales.set(dueno, { dueno, numeroMovimientos: 0, cantidad: 0, monto: 0, clasificaciones: new Map() });
            }
            const total = totales.get(dueno);
            const enGalones = esUnidadGalon(unidad);
            const valores = { numeroMovimientos, cantidad: enGalones ? cantidad : 0, monto };
            acumularTotales(total, valores);
            if (porClasificacion) {
                if (!total.clasificaciones.has(clasificacion)) {
                    total.clasificaciones.set(clasificacion, { numeroMovimientos: 0, cantidad: 0, monto: 0 });
                }
                acumularTotales(total.clasificaciones.get(clasificacion), valores);
            }
        }
        const ordenados = Array.from(totales.values()).sort((a, b) =>
            Number(!a.dueno) - Number(!b.dueno) || a.dueno.localeCompare(b.dueno, 'es-PE'));
        return ordenados.flatMap((total) => {
            const dueno = total.dueno || 'Sin dueño';
            const fila = (grupo, clasificacion, clase) => ({
                clase, grupo, etiquetas: porClasificacion ? [dueno, clasificacion] : [dueno]
            });
            const detalle = Array.from(total.clasificaciones).sort(([a], [b]) => a.localeCompare(b, 'es-PE'));
            return [
                fila(total, 'Total del dueño', porClasificacion ? 'subtotal' : ''),
                ...detalle.map(([clasificacion, grupo]) => fila(grupo, clasificacion, 'clasificacion'))
            ];
        });
    };

    const celdasDueno = ({ etiquetas, grupo }) => [
        ...etiquetas, formatoMovimientos.format(grupo.numeroMovimientos), ...totalesResumen(grupo, formatoSoles)
    ];

    const agruparResumen = (movimientos, porClasificacion = false) => {
        const grupos = new Map();
        movimientos.forEach((mov) => {
            const key = JSON.stringify([mov.fechaEmision, mov.productoId, mov.tipo, porClasificacion ? mov.clasificacion : '']);
            if (!grupos.has(key)) grupos.set(key, { ...mov, numeroMovimientos: 0, cantidad: 0, monto: 0, movimientos: [] });
            const grupo = grupos.get(key);
            acumularTotales(grupo, mov);
            grupo.movimientos.push(mov);
        });
        return Array.from(grupos.values()).sort((a, b) =>
            (a.fechaEmision || '9999-99-99').localeCompare(b.fechaEmision || '9999-99-99')
            || compararProductoTipo(a, b)
            || (porClasificacion ? a.clasificacion.localeCompare(b.clasificacion, 'es-PE') : 0));
    };

    const sumarPorProductoTipo = (grupos, porClasificacion) => {
        const totales = new Map();
        for (const grupo of grupos) {
            const { productoId, producto, unidad, tipo, clasificacion } = grupo;
            const clave = JSON.stringify([productoId, unidad, tipo]);
            if (!totales.has(clave)) {
                totales.set(clave, {
                    productoId, producto, unidad, tipo, numeroMovimientos: 0, cantidad: 0, monto: 0, categorias: new Map()
                });
            }
            const total = totales.get(clave);
            acumularTotales(total, grupo);
            if (porClasificacion) {
                if (!total.categorias.has(clasificacion)) {
                    total.categorias.set(clasificacion, { numeroMovimientos: 0, cantidad: 0, monto: 0 });
                }
                acumularTotales(total.categorias.get(clasificacion), grupo);
            }
        }
        return Array.from(totales.values()).sort(compararProductoTipo).flatMap(({ categorias, ...total }) => {
            if (!porClasificacion) return [total];
            const desglose = Array.from(categorias, ([clasificacion, importes]) => ({ ...total, clasificacion, ...importes }))
                .sort((a, b) => a.clasificacion.localeCompare(b.clasificacion, 'es-PE'));
            if (desglose.length > 1) desglose.push(total);
            return desglose;
        });
    };

    const prepararResumenMensual = (grupos, porClasificacion) => {
        const meses = new Map();
        const sinEmision = [];
        for (const grupo of grupos) {
            if (!grupo.fechaEmision) {
                sinEmision.push(grupo);
                continue;
            }
            const mes = grupo.fechaEmision.slice(0, 7);
            if (!meses.has(mes)) meses.set(mes, []);
            meses.get(mes).push(grupo);
        }
        const secciones = Array.from(meses, ([mes, diarios]) => {
            const nombre = formatoMes.format(new Date(`${mes}-01T00:00:00Z`));
            return {
                titulo: nombre[0].toUpperCase() + nombre.slice(1),
                diarios,
                totales: sumarPorProductoTipo(diarios, porClasificacion)
            };
        });
        if (sinEmision.length) secciones.push({ titulo: 'Sin emisión', diarios: sinEmision, totales: [] });
        if (meses.size > 1) {
            secciones.push({
                titulo: 'Total de los meses mostrados',
                diarios: [],
                totales: sumarPorProductoTipo(Array.from(meses.values()).flat(), porClasificacion),
                acumulado: true
            });
        }
        return secciones;
    };

    const filasResumenMensual = (secciones, tipo) => secciones.flatMap(({ titulo, diarios, totales, acumulado }) => {
        const delTipo = (grupo) => !tipo || grupo.tipo === tipo;
        const filas = diarios.filter(delTipo).map((grupo) => ({
            texto: fechaResumen(grupo.fechaEmision), clase: 'diario', grupo
        }));
        const sumas = totales.filter(delTipo).map((grupo) => ({
            texto: acumulado ? 'Total' : 'Subtotal mensual', clase: acumulado ? 'total' : 'subtotal', grupo
        }));
        if (!filas.length && !sumas.length) return [];
        return [{ texto: titulo, clase: acumulado ? 'acumulado' : 'mes' }, ...filas, ...sumas];
    });

    const columnasResumenEmision = (porClasificacion) => [
        'Fecha de emisión', 'Tipo', 'Producto', ...(porClasificacion ? ['Clasificación'] : []),
        'Und.', 'Movimientos', 'Cantidad', 'Importe (S/)'
    ];
    const columnasDuenos = (porClasificacion) => [
        'Dueño', ...(porClasificacion ? ['Clasificación'] : []), 'Movimientos', 'Galones', 'Importe (S/)'
    ];
    const etiquetasResumen = (grupo, porClasificacion) => [
        grupo.producto,
        ...(porClasificacion ? [grupo.clasificacion || 'Todas las seleccionadas'] : []),
        grupo.unidad
    ];
    const celdasResumen = (grupo, porClasificacion, formatoMonto) => [
        ...etiquetasResumen(grupo, porClasificacion),
        formatoMovimientos.format(grupo.numeroMovimientos),
        ...totalesResumen(grupo, formatoMonto)
    ];

    const resaltarEtiquetaPdf = (cell) => {
        const color = coloresEtiquetasPdf.get(cell.raw);
        if (color) Object.assign(cell.styles, { fontStyle: 'bold', textColor: color });
    };

    const observacionResumenPdf = (content) => {
        if (!patronObservacionPdf.test(content)) return content;
        const palabras = content.split(' ').map((palabra) => palabra.split(patronObservacionPdf)
            .flatMap((texto, index) => texto ? [{
                texto,
                color: index % 2 ? (/^VDC-/i.test(texto) ? negroPdf : rojoPdf) : undefined
            }] : []));
        return { content, palabras };
    };

    const ajustarTextoPdf = (doc, palabras, estilos, ancho) => {
        let linea = [];
        let anchoLinea = 0;
        const lineas = [linea];
        const nuevaLinea = () => {
            linea = [];
            lineas.push(linea);
            anchoLinea = 0;
        };
        const agregar = (texto, color, anchoParte) => {
            const anterior = linea.at(-1);
            if (anterior && anterior.color === color) {
                anterior.texto += texto;
                anterior.ancho += anchoParte;
            } else {
                linea.push({ texto, color, ancho: anchoParte });
            }
            anchoLinea += anchoParte;
        };

        doc.setFont(estilos.font, estilos.fontStyle);
        const espacio = doc.getTextWidth(' ');
        for (const palabra of palabras) {
            if (palabra === null) {
                nuevaLinea();
                continue;
            }
            const partes = palabra.map(({ texto, color }) => {
                doc.setFont(estilos.font, color ? 'bold' : estilos.fontStyle);
                return { texto, color, ancho: doc.getTextWidth(texto) };
            });
            const anchoPalabra = partes.reduce((suma, parte) => suma + parte.ancho, 0);
            if (linea.length && anchoLinea + espacio + anchoPalabra > ancho) nuevaLinea();
            if (linea.length) agregar(' ', undefined, espacio);
            for (const parte of partes) {
                if (anchoLinea + parte.ancho <= ancho) {
                    agregar(parte.texto, parte.color, parte.ancho);
                    continue;
                }
                doc.setFont(estilos.font, parte.color ? 'bold' : estilos.fontStyle);
                for (const caracter of parte.texto) {
                    const anchoCaracter = doc.getTextWidth(caracter);
                    if (linea.length && anchoLinea + anchoCaracter > ancho) nuevaLinea();
                    agregar(caracter, parte.color, anchoCaracter);
                }
            }
        }
        doc.setFont(estilos.font, estilos.fontStyle);
        return lineas;
    };

    const dibujarTextoPdf = (doc, cell, texto) => {
        const lineas = texto.lineas.slice(texto.siguiente, texto.siguiente + cell.text.length);
        texto.siguiente += lineas.length;
        const { styles } = cell;
        const punto = cell.getTextPos();
        const altoLinea = styles.fontSize * doc.getLineHeightFactor() / doc.internal.scaleFactor;
        let y = punto.y - (lineas.length - 1) * altoLinea / 2;
        for (const linea of lineas) {
            let x = punto.x;
            for (const parte of linea) {
                const color = parte.color ?? styles.textColor;
                doc.setFont(styles.font, parte.color ? 'bold' : styles.fontStyle);
                doc.setTextColor(...(Array.isArray(color) ? color : [color]));
                doc.text(parte.texto, x, y, { baseline: 'middle' });
                x += parte.ancho;
            }
            y += altoLinea;
        }
    };

    const notaApertura = 'Cada producto, unidad y grifo parte de 0.000. Abren período las entradas con factura o de más de 1000 GLN. El saldo inicial y los ingresos de merma solo suman.';
    const modosKardex = {
        vdc: {
            titulo: 'Kardex VDC',
            orden: 'Día y hora de emisión. El VDC desempata y orienta la posición de los movimientos sin hora.'
        },
        registro: {
            titulo: 'Kardex de registro',
            orden: 'Fecha y hora de registro, aunque la emisión sea de otro día. El número de movimiento resuelve empates.'
        }
    };

    const nombreResumenEmision = (modo) => {
        const sufijo = (report.fileBase || '').replace(/^Movimientos_Combustible_/, '');
        if (!modo) return `Combustible_por_emision${sufijo ? '_' + sufijo : ''}`;
        return [modosKardex[modo].titulo, 'Combustible por emisión', sufijo].filter(Boolean).join(' - ');
    };

    const patronVdc = /(?<![\p{L}\p{N}_])VDC-([0-9]+)(?![\p{L}\p{N}_])/iu;
    const compararVdc = new Intl.Collator('es-PE', { numeric: true }).compare;
    const horaEmision = (mov) => mov.emision.split(' ')[1] || '';

    const ordenarDiaPorHoraVdc = (movimientos) => {
        const filas = movimientos.map((mov) => ({
            mov, hora: horaEmision(mov), vdc: mov.observacion.match(patronVdc)?.[1] || ''
        }));
        const conHora = filas.filter((fila) => fila.hora).sort((a, b) =>
            a.hora.localeCompare(b.hora) || compararVdc(a.vdc, b.vdc) || a.mov.id - b.mov.id);
        conHora.forEach((fila, indice) => { fila.indice = indice; });
        const conVdc = filas.filter((fila) => fila.vdc).sort((a, b) =>
            compararVdc(a.vdc, b.vdc) || Number(!a.hora) - Number(!b.hora) || a.mov.id - b.mov.id);

        // Al recorrer los VDC, avanzamos por las horas reales sin retroceder si un código está fuera de secuencia.
        // Un VDC sin hora sigue al último código menor o igual ya ubicado, sin asignarle una hora ficticia.
        const orden = [];
        let siguiente = 0;
        while (siguiente < conHora.length && !conHora[siguiente].vdc) orden.push(conHora[siguiente++].mov);
        for (const fila of conVdc) {
            if (!fila.hora) {
                orden.push(fila.mov);
                continue;
            }
            while (siguiente <= fila.indice) orden.push(conHora[siguiente++].mov);
        }
        while (siguiente < conHora.length) orden.push(conHora[siguiente++].mov);
        const sinReferencia = filas.filter((fila) => !fila.hora && !fila.vdc).map((fila) => fila.mov);
        return orden.concat(sinReferencia.sort((a, b) => a.id - b.id));
    };

    const etiquetaSalida = (clase) => `Salidas [${clase}]`;
    // El DATETIME original conserva los segundos y evita interpretar la fecha en el huso del navegador.
    const compararRegistro = (a, b) => (a.registroIso || '9999-12-31 23:59:59')
        .localeCompare(b.registroIso || '9999-12-31 23:59:59') || a.id - b.id;

    const abrePeriodoKardex = (mov) => {
        if (mov.tipo !== 'ENTRADA' || !mov.fechaEmision) return false;
        const texto = normalize(mov.observacion).replace(/[^\p{L}\p{N}]+/gu, ' ');
        if (/\b(?:saldo inicial|ingreso (?:de )?merma)\b/.test(texto)) return false;
        // La cantidad del resumen ya viene expresada en milésimas.
        return Boolean(mov.factura) || (esUnidadGalon(mov.unidad) && mov.cantidad > 1000 * 1000);
    };

    const prepararDetalleEntreEntradas = (grupos, modo) => {
        // Los grupos ya vienen por día de emisión, con las filas sin emisión al final.
        // Registro reúne todos los días fechados para ordenar también entre días distintos.
        const bloques = new Map();
        for (const grupo of grupos) {
            const clave = modo === 'registro' && grupo.fechaEmision ? 'registro' : grupo.fechaEmision;
            if (!bloques.has(clave)) bloques.set(clave, []);
            bloques.get(clave).push(...grupo.movimientos);
        }

        // Ambos formatos usan la misma secuencia de movimientos y cierres, con cantidades en milésimas.
        const filas = [];
        const vacio = () => ({ numeroMovimientos: 0, cantidad: 0, monto: 0 });
        const abiertos = new Map();
        const cerrar = (periodo, siguiente = null) => {
            periodo.saldoFinal = periodo.saldoInicial === null ? null : periodo.saldoInicial + periodo.diferencia;
            filas.push({ cierre: periodo, siguiente });
        };
        const cerrarPendientes = () => {
            for (const periodo of abiertos.values()) cerrar(periodo);
            abiertos.clear();
        };
        for (const [bloque, movimientos] of bloques) {
            // Sin emisión queda al final, fuera del saldo acumulado en ambos kardex.
            if (!bloque) cerrarPendientes();
            const orden = modo === 'registro' ? movimientos.sort(compararRegistro) : ordenarDiaPorHoraVdc(movimientos);
            for (const mov of orden) {
                const fecha = mov.fechaEmision;
                const clave = JSON.stringify([mov.productoId, mov.unidad, mov.grifoId || mov.grifo]);
                const entrada = mov.tipo === 'ENTRADA';
                const abrePeriodo = abrePeriodoKardex(mov);
                let periodo = abiertos.get(clave);
                if (!periodo || abrePeriodo) {
                    if (periodo) cerrar(periodo, mov);
                    // Solo se arrastra el cierre anterior de este producto, unidad y grifo dentro de la selección.
                    const saldoInicial = fecha ? (periodo?.saldoFinal ?? 0) : null;
                    periodo = {
                        referencia: mov,
                        saldoInicial,
                        nombre: !fecha ? 'Sin emisión' : abrePeriodo ? `Entrada #${mov.id}` : 'Sin abastecimiento previo',
                        inicio: abrePeriodo ? mov : null,
                        entradas: vacio(), salidas: vacio(), porClase: new Map(), movimientos: [],
                        diferencia: 0, sinHora: 0
                    };
                    abiertos.set(clave, periodo);
                }
                if (entrada) {
                    acumularTotales(periodo.entradas, mov);
                } else {
                    acumularTotales(periodo.salidas, mov);
                    if (!periodo.porClase.has(mov.clasificacion)) periodo.porClase.set(mov.clasificacion, vacio());
                    acumularTotales(periodo.porClase.get(mov.clasificacion), mov);
                    if (fecha && !horaEmision(mov)) periodo.sinHora++;
                }
                const neto = entrada ? mov.cantidad : -mov.cantidad;
                periodo.movimientos.push(mov);
                periodo.diferencia += neto;
                filas.push({ mov, periodo: periodo.nombre, neto, abrePeriodo });
            }
        }
        cerrarPendientes();
        return filas;
    };

    const filaSubtotalPdf = (lineas, total) => {
        const palabras = [];
        for (const linea of lineas) {
            if (palabras.length) palabras.push(null);
            linea.forEach(({ texto, color }, index) => {
                if (index) palabras.push([{ texto: '·' }]);
                for (const palabra of texto.split(' ')) palabras.push([{ texto: palabra, color }]);
            });
        }
        const content = lineas.map((linea) => linea.map(({ texto }) => texto).join(' · ')).join('\n');
        return [{ content, colSpan: 9, palabras }, ...totalesResumen(total, formatoSoles)];
    };

    // En pantalla y PDF el cierre acompaña al último movimiento de su cuenta.
    // Excel conserva los períodos en el orden de sus cortes y el siguiente abastecimiento como límite.
    function* filasKardex(filas) {
        const porUltimoMovimiento = new Map();
        const etiquetaFinal = report.hastaHoy ? 'Hasta hoy' : 'Hasta el corte';
        for (const { cierre, siguiente } of filas) {
            if (!cierre) continue;
            const { movimientos, saldoInicial } = cierre;
            const ultimo = movimientos[movimientos.length - 1];
            const marcaFin = !siguiente && saldoInicial !== null ? etiquetaFinal : '';
            porUltimoMovimiento.set(ultimo, { cierre, marcaFin });
        }
        for (const fila of filas) {
            if (!fila.mov) continue;
            yield fila;
            const fin = porUltimoMovimiento.get(fila.mov);
            if (fin) yield fin;
        }
    }

    const tituloCierre = (referencia, titulo, marcaFin) =>
        [colorProducto(referencia).nombre, titulo, marcaFin].filter(Boolean).join(' · ');

    const fechaLimite = (mov) => mov.emision + (horaEmision(mov) ? '' : ' sin hora');

    // Una sola fila indivisible mantiene juntos el desglose y la diferencia, incluso al cambiar de página.
    const bloquePeriodoPdf = (doc, ancho, periodo, modo, marcaFin) => {
        const { inicio, nombre, referencia, porClase } = periodo;
        const factura = inicio?.factura ? `Factura ${inicio.factura}` : 'Sin factura identificada';
        const fecha = inicio && (modo === 'registro' ? inicio.registro : fechaLimite(inicio));
        const encabezado = inicio ? `Cierre de la entrada #${inicio.id}   ·   ${fecha}     |     ${factura}` : nombre;
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(8);
        const titulo = doc.splitTextToSize(tituloCierre(referencia, encabezado, marcaFin), ancho * .56 - 6);
        const producto = doc.splitTextToSize(`${referencia.producto}   ·   ${referencia.grifo}`, ancho * .44 - 6);
        const altoTitulo = 4 + Math.max(titulo.length, producto.length) * 3.4;
        const clases = [...porClase.keys()].sort((a, b) => a.localeCompare(b, 'es-PE'));
        const filasSaldo = periodo.saldoInicial === null ? 0 : 1;
        // Entrada y total de salidas preceden al desglose, incluso con una sola clasificación.
        const filas = filasSaldo + 2 + clases.length;
        const altoFila = 5.6;
        const altoCabecera = 6;
        const altoCierre = periodo.saldoInicial === null ? 9 : 14;
        return [{
            content: '', colSpan: 12, periodo, titulo, producto, altoTitulo, clases, altoCabecera, altoFila, altoCierre,
            styles: { minCellHeight: altoTitulo + altoCabecera + filas * altoFila + altoCierre, cellPadding: 0 }
        }];
    };

    const dibujarPeriodoPdf = (doc, cell) => {
        const { periodo, titulo, producto, altoTitulo, clases, altoCabecera, altoFila, altoCierre } = cell.raw;
        const { entradas, salidas, porClase, diferencia, saldoInicial, saldoFinal, referencia, sinHora } = periodo;
        const { x, y, width: ancho } = cell;
        const cuerpo = y + altoTitulo;
        const fin = x + ancho;
        const tinta = [18, 42, 64];
        const tenue = [69, 90, 110];
        const colorNeto = diferencia < 0 ? rojoPdf : diferencia > 0 ? verdePdf : tinta;
        const texto = (valor, px, py, size, color, align = 'left', bold = false) => {
            doc.setFont('helvetica', bold ? 'bold' : 'normal');
            doc.setFontSize(size);
            doc.setTextColor(...color);
            doc.text(valor, px, py, { align, baseline: 'middle' });
        };
        const cantidad = (valor) => formatoCantidad.format(valor / 1000);
        const colCantidad = x + ancho / 2;
        const colMov = x + ancho * .73;
        const colImporte = fin - 4;
        // Centramos cada columna por su cifra más ancha y alineamos las filas por la derecha.
        const tamanoNumero = 8.5;
        const tamanoMov = 8;
        const cantidades = [entradas.cantidad, salidas.cantidad, ...clases.map(clase => porClase.get(clase).cantidad)];
        if (saldoInicial !== null) cantidades.push(saldoInicial);
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(tamanoNumero);
        const finCantidad = colCantidad + Math.max(...cantidades.map(valor => doc.getTextWidth(cantidad(valor)))) / 2;
        doc.setFontSize(tamanoMov);
        const maxMov = Math.max(entradas.numeroMovimientos, salidas.numeroMovimientos);
        const finMov = colMov + doc.getTextWidth(formatoMovimientos.format(maxMov)) / 2;

        doc.setFillColor(...colorProducto(referencia).fondo);
        doc.rect(x, y, ancho, altoTitulo, 'F');
        titulo.forEach((linea, i) => texto(linea, x + 3, y + 3.7 + i * 3.4, 8, tinta, 'left', true));
        producto.forEach((linea, i) => texto(linea, fin - 3, y + 3.7 + i * 3.4, 8, tinta, 'right', true));

        doc.setFillColor(239, 244, 249);
        doc.rect(x, cuerpo, ancho, altoCabecera, 'F');
        const cabecera = cuerpo + altoCabecera / 2;
        texto('Concepto', x + 10, cabecera, 7.5, tenue, 'left', true);
        texto(`Cantidad (${referencia.unidad})`, colCantidad, cabecera, 7.5, tenue, 'center', true);
        texto('Movimientos', colMov, cabecera, 7.5, tenue, 'center', true);
        texto('Importe', colImporte, cabecera, 7.5, tenue, 'right', true);

        let py = cuerpo + altoCabecera;
        doc.setFillColor(250, 252, 254);
        doc.rect(x, py, ancho, cell.height - altoTitulo - altoCabecera - altoCierre, 'F');
        const fila = (signo, etiqueta, grupo, color, desglose = false) => {
            const esTotal = grupo === salidas;
            const tamano = desglose ? 8 : 8.5;
            const medio = py + altoFila / 2;
            if (signo) texto(signo, x + 5, medio, 11, color, 'center', true);
            texto(etiqueta, x + (desglose ? 18 : 10), medio, tamano, color, 'left', !desglose);
            if (esTotal && sinHora) {
                texto(`(${sinHora} sin hora)`, x + 12 + doc.getTextWidth(etiqueta), medio, 7.5, tenue);
            }
            texto(cantidad(grupo.cantidad), finCantidad, medio, tamanoNumero, color, 'right', !desglose);
            if (grupo.numeroMovimientos !== undefined) {
                texto(formatoMovimientos.format(grupo.numeroMovimientos), finMov, medio, tamanoMov, color, 'right', esTotal);
                texto(formatoSoles.format(grupo.monto / 10000), colImporte, medio, tamanoNumero, color, 'right', esTotal);
            }
            py += altoFila;
        };
        // El saldo ya viene del cierre anterior y no representa un movimiento ni un importe.
        if (saldoInicial !== null) {
            fila('', 'Saldo inicial', { cantidad: saldoInicial }, saldoInicial < 0 ? rojoPdf : tinta);
        }
        fila('+', entradas.numeroMovimientos > 1 ? 'Entradas' : 'Entrada', entradas, verdePdf);
        fila('–', 'Total de salidas', salidas, rojoPdf);
        for (const clase of clases) {
            fila('', etiquetaSalida(clase), porClase.get(clase), rojoPdf, true);
        }

        const neto = (diferencia > 0 ? '+' : '') + cantidad(diferencia);
        doc.setFillColor(239, 244, 249);
        doc.rect(x, py, ancho, altoCierre, 'F');
        if (saldoInicial === null) {
            texto('Diferencia del período', x + 10, py + 4.5, 9, tinta, 'left', true);
            texto('Sin emisión · Fuera del saldo acumulado', colCantidad, py + 4.5, 8.5, tenue, 'center');
            texto(`${neto} ${referencia.unidad}`, colImporte, py + 4.5, 11, colorNeto, 'right', true);
            return;
        }
        const tercio = ancho / 3;
        doc.setFillColor(...(saldoFinal < 0 ? [255, 240, 237] : [228, 245, 237]));
        doc.rect(x + 2 * tercio, py, tercio, altoCierre, 'F');
        const saldo = (indice, rotulo, valor, color) => {
            const centro = x + (indice + .5) * tercio;
            texto(rotulo, centro, py + 3.5, 8, tenue, 'center', true);
            texto(`${valor} ${referencia.unidad}`, centro, py + 9.5, 11, color, 'center', true);
        };
        saldo(0, 'Saldo inicial', cantidad(saldoInicial), saldoInicial < 0 ? rojoPdf : tinta);
        texto('+', x + tercio, py + 3.5, 10, tenue, 'center', true);
        saldo(1, 'Diferencia del período', neto, colorNeto);
        texto('=', x + 2 * tercio, py + 3.5, 10, tenue, 'center', true);
        saldo(2, 'Saldo final', cantidad(saldoFinal), saldoFinal < 0 ? rojoPdf : verdePdf);
    };

    const exportResumenPdf = async (grupos, secciones, contexto) => {
        const { modo } = contexto;
        const kardex = modosKardex[modo];
        const doc = await window.N360PDF.createDocument({
            orientation: 'landscape',
            title: kardex ? `SALDOS POR EMISIÓN · ${kardex.titulo.toUpperCase()}` : 'COMBUSTIBLE POR FECHA DE EMISIÓN',
            docCode: report.docCode || 'COM_RPT_HIST_COMB',
            userName: report.generatedBy || '',
            dni: report.dni || '',
            logoLeft: report.logoLeft,
            logoRight: report.logoRight,
            useCover: false,
            content: function (doc) {
                const left = 12.7;
                const right = 12.7;
                const width = doc.internal.pageSize.getWidth() - left - right;
                const layout = {
                    margin: { left, right, top: 32, bottom: 22 },
                    rowPageBreak: 'avoid',
                    styles: { fontSize: 8, cellPadding: 1.4, valign: 'middle', overflow: 'linebreak' },
                    headStyles: { fillColor: [18, 42, 64], textColor: 255 },
                    alternateRowStyles: { fillColor: [245, 248, 252] }
                };
                const titulo = (texto, y) => {
                    doc.setFont('helvetica', 'bold');
                    doc.setFontSize(12);
                    doc.setTextColor(18, 42, 64);
                    doc.text(texto, left, y);
                };
                titulo('Resumen por fecha de emisión', 36);
                drawFilters(doc, left, 40, width, contexto.filtros);
                doc.setFont('helvetica', 'normal');
                doc.setFontSize(8);
                doc.text(contexto.alcance, left, 63);
                const filasResumen = filasResumenMensual(secciones);
                const columnasResumen = columnasResumenEmision(contexto.porClasificacion);
                const numeroColumnas = columnasResumen.length;
                const estilosResumen = {
                    mes: { fillColor: [224, 235, 245], fontStyle: 'bold' },
                    subtotal: { fillColor: [237, 246, 242], fontStyle: 'bold' },
                    acumulado: { fillColor: [30, 65, 90], textColor: 255, fontStyle: 'bold' },
                    total: { fillColor: [223, 239, 231], fontStyle: 'bold' }
                };
                doc.autoTable({
                    ...layout,
                    startY: 70,
                    head: [columnasResumen],
                    body: filasResumen.map(({ texto, grupo }) => grupo
                        ? [texto, tipoResumen[grupo.tipo], ...celdasResumen(grupo, contexto.porClasificacion, formatoSoles)]
                        : [{ content: texto, colSpan: numeroColumnas }]),
                    columnStyles: {
                        [numeroColumnas - 3]: { halign: 'right' },
                        [numeroColumnas - 2]: { halign: 'right' },
                        [numeroColumnas - 1]: { halign: 'right' }
                    },
                    didParseCell: (data) => {
                        if (data.section !== 'body') return;
                        const { clase, grupo } = filasResumen[data.row.index];
                        const estilo = estilosResumen[clase];
                        if (kardex && clase === 'diario' && data.column.index === 2) {
                            data.cell.styles.fillColor = colorProducto(grupo).fondo;
                        }
                        if (estilo) Object.assign(data.cell.styles, estilo);
                        if (data.column.index === 1 || (contexto.porClasificacion && data.column.index === 3)) {
                            resaltarEtiquetaPdf(data.cell);
                        }
                    }
                });

                const textosDetalle = new WeakMap();
                const detalle = [];
                const iniciosPeriodo = new Set();
                const fechasDetalle = (emision, registro) => {
                    if (!kardex) return [emision];
                    return modo === 'registro' ? [registro, emision] : [emision, registro];
                };
                const columnasFecha = fechasDetalle('Fecha de emisión', 'Registro');
                const anchosDetalle = kardex
                    ? [24, 24, 12, 16, 34, 10, 18, 23, 20, 45, 21, 24]
                    : [25, 13, 17, 39, 11, 21, 26, 24, 51, 21, 23];
                const colTipo = columnasFecha.length + 1;
                const agregarMovimiento = (mov) => {
                    const fecha = mov.fechaEmision ? mov.emision : fechaResumen(mov.fechaEmision);
                    const sinHora = kardex && mov.fechaEmision && !horaEmision(mov);
                    detalle.push([
                        ...fechasDetalle(sinHora ? { content: `${fecha}\nSin hora`, styles: { textColor: [137, 60, 18] } } : fecha, mov.registro),
                        mov.id, tipoResumen[mov.tipo], kardex ? { content: mov.producto, colorProducto: colorProducto(mov) } : mov.producto,
                        mov.unidad, mov.nota,
                        mov.grifo, mov.placa, observacionResumenPdf(mov.observacion),
                        ...totalesResumen(mov, formatoSoles)
                    ]);
                };
                const agregarSubtotal = (grupo) => {
                    const fecha = fechaResumen(grupo.fechaEmision);
                    const tipo = tipoResumen[grupo.tipo];
                    const subtotal = [
                        { texto: 'Subtotal' }, { texto: fecha }, { texto: tipo, color: coloresEtiquetasPdf.get(tipo) },
                        { texto: `${grupo.producto} ${grupo.unidad}` }
                    ];
                    if (contexto.porClasificacion) {
                        subtotal.push({ texto: grupo.clasificacion, color: coloresEtiquetasPdf.get(grupo.clasificacion) });
                    }
                    subtotal.push({ texto: textoMovimientos(grupo.numeroMovimientos) });
                    detalle.push(filaSubtotalPdf([subtotal], grupo));
                };
                if (kardex) {
                    for (const { mov, cierre, marcaFin, abrePeriodo } of filasKardex(contexto.entreEntradas)) {
                        if (abrePeriodo) iniciosPeriodo.add(detalle.length);
                        if (mov) agregarMovimiento(mov);
                        else detalle.push(bloquePeriodoPdf(doc, width, cierre, modo, marcaFin));
                    }
                } else {
                    for (const grupo of grupos) {
                        grupo.movimientos.slice().sort((a, b) => a.id - b.id).forEach(agregarMovimiento);
                        agregarSubtotal(grupo);
                    }
                }
                doc.addPage();
                titulo(kardex ? 'Movimientos y saldos entre abastecimientos' : 'Detalle de movimientos por fecha de emisión', 36);
                let inicioDetalle = 41;
                if (kardex) {
                    doc.setFont('helvetica', 'normal');
                    doc.setFontSize(8);
                    const lineas = doc.splitTextToSize(`${notaApertura} Solo se acumulan movimientos visibles con emisión. ${kardex.orden}`, width);
                    doc.text(lineas, left, inicioDetalle);
                    inicioDetalle += 4 * lineas.length;
                }
                // Solo se separan visualmente las entradas que abren período.
                const espacioEntrada = 6;
                const separarEntrada = (row) => row.index > 0 && iniciosPeriodo.has(row.index);
                doc.autoTable({
                    ...layout,
                    startY: inicioDetalle,
                    head: [[...columnasFecha, 'Mov.', 'Tipo', 'Producto', 'Und.', 'Nota', 'Grifo', 'Placa',
                        'Observación', 'Cantidad', 'Importe (S/)']],
                    body: detalle,
                    styles: { ...layout.styles, fontSize: 7, cellPadding: 1.1 },
                    columnStyles: Object.fromEntries(anchosDetalle.map((cellWidth, column) =>
                        [column, { cellWidth, ...(column >= anchosDetalle.length - 2 ? { halign: 'right' } : {}) }])),
                    // AutoTable comprueba la celda más alta para decidir si debe cambiar de página.
                    // Reservar el cierre al paginar y devolver a la fila su altura real al dibujarla.
                    willDrawPage: ({ table, pageNumber }) => {
                        if (!kardex || pageNumber !== 1) return;
                        const { top, bottom } = table.settings.margin;
                        const disponible = doc.internal.pageSize.getHeight() - top - bottom - table.getHeadHeight(table.columns);
                        table.body.forEach((fila, i) => {
                            if (!fila.raw[0].periodo) return;
                            const anterior = table.body[i - 1];
                            const alto = anterior.height + fila.height;
                            if (alto <= disponible) anterior.cells[0].height = alto;
                        });
                    },
                    willDrawCell: ({ cell, column, row, section }) => {
                        if (kardex && section === 'body' && column.index === 0) cell.height = row.height;
                    },
                    didParseCell: (data) => {
                        if (data.section !== 'body') return;
                        const { cell, column } = data;
                        if (separarEntrada(data.row)) {
                            cell.styles.cellPadding = { top: 1.1 + espacioEntrada, bottom: 1.1, left: 1.1, right: 1.1 };
                            cell.styles.fillColor = [239, 248, 244];
                        }
                        if (cell.raw.colorProducto) cell.styles.fillColor = cell.raw.colorProducto.fondo;
                        if (data.row.raw[0].colSpan === 9) {
                            cell.styles.fillColor = [221, 235, 248];
                            cell.styles.fontStyle = 'bold';
                        } else if (column.index === colTipo) {
                            resaltarEtiquetaPdf(cell);
                        }
                        if (!cell.raw.palabras) return;
                        cell.styles.overflow = (_text, ancho) => {
                            const lineas = ajustarTextoPdf(doc, cell.raw.palabras, cell.styles, ancho);
                            textosDetalle.set(cell.raw, { lineas, siguiente: 0 });
                            // AutoTable pagina por cantidad de líneas. El texto se dibuja con sus estilos en didDrawCell.
                            return lineas.map(() => '');
                        };
                    },
                    didDrawCell: ({ cell, row, column, section }) => {
                        if (section === 'body' && column.index === anchosDetalle.length - 1 && separarEntrada(row)) {
                            doc.setFillColor(255, 255, 255);
                            doc.rect(left, cell.y, width, espacioEntrada, 'F');
                        }
                        if (cell.raw.periodo) return dibujarPeriodoPdf(doc, cell);
                        const texto = textosDetalle.get(cell.raw);
                        if (texto && cell.text.length) dibujarTextoPdf(doc, cell, texto);
                    }
                });

                if (contexto.consolidadoDuenos.length) {
                    const columnas = columnasDuenos(contexto.porClasificacion);
                    const columnaMovimientos = columnas.length - 3;
                    let y = doc.lastAutoTable.finalY + 8;
                    if (y + 24 > doc.internal.pageSize.getHeight() - layout.margin.bottom) {
                        doc.addPage();
                        y = 36;
                    }
                    titulo('Consolidado por dueño', y);
                    doc.autoTable({
                        ...layout,
                        startY: y + 5,
                        head: [columnas],
                        body: contexto.consolidadoDuenos.map(celdasDueno),
                        columnStyles: {
                            [columnaMovimientos]: { halign: 'right', cellWidth: 40 },
                            [columnaMovimientos + 1]: { halign: 'right', cellWidth: 40 },
                            [columnaMovimientos + 2]: { halign: 'right', cellWidth: 48 }
                        },
                        didParseCell: (data) => {
                            if (data.section !== 'body') return;
                            const { clase } = contexto.consolidadoDuenos[data.row.index];
                            if (clase === 'subtotal') Object.assign(data.cell.styles, estilosResumen.subtotal);
                            if (clase === 'clasificacion' && data.column.index === 0) data.cell.styles.textColor = [84, 101, 122];
                            if (clase === 'clasificacion' && data.column.index === 1) resaltarEtiquetaPdf(data.cell);
                        }
                    });
                }
            }
        });
        doc.save(`${nombreResumenEmision(modo)}.pdf`);
    };

    const exportResumenExcel = (grupos, secciones, { modo, filtros, alcance, porClasificacion, consolidadoDuenos, entreEntradas }) => {
        const { utils, writeFile } = window.XLSX;
        const libro = utils.book_new();
        const porDuenos = consolidadoDuenos.length > 0;
        const kardex = modosKardex[modo];
        const titulo = kardex ? `Saldos por emisión · ${kardex.titulo}` : 'Combustible por fecha de emisión';
        const anchos = {
            'Fecha en observación': 34, 'Fecha de emisión': 24, 'Fecha y hora de registro': 28,
            Producto: 36, Clasificación: 36, 'Und.': 10, 'Mov.': 12,
            Grifo: 32, Dueño: 38, Observación: 60, 'Importe (S/)': 22,
            'Período': 29, Factura: 21, Desde: 26, 'Hasta (excl.)': 26,
            'Total de salidas': 21, 'Diferencia': 18, 'Cantidad neta': 18
        };
        const agregarHoja = (nombre, columnas, filas, filtrar = false, nota = '', colores = null) => {
            const encabezado = [[`${titulo} · ${nombre}`], [filtros], [alcance], nota ? [nota] : []];
            const hoja = utils.aoa_to_sheet([...encabezado, columnas, ...filas]);
            hoja['!cols'] = columnas.map((columna) => ({ wch: anchos[columna] || Math.max(16, columna.length + 4) }));
            if (colores) {
                columnas.forEach((nombre, c) => {
                    const color = colores.get(nombre);
                    if (!color) return;
                    hoja[utils.encode_cell({ r: encabezado.length, c })].z = `General;General;General;${color}@`;
                    for (let i = 1; i <= filas.length; i++) {
                        const celda = hoja[utils.encode_cell({ r: encabezado.length + i, c })];
                        celda.z = color + (celda.z || '#,##0');
                    }
                });
            }
            if (filtrar) {
                hoja['!autofilter'] = { ref: utils.encode_range({
                    s: { r: encabezado.length, c: 0 },
                    e: { r: encabezado.length + filas.length, c: columnas.length - 1 }
                }) };
            }
            utils.book_append_sheet(libro, hoja, nombre);
        };
        const fechaExcel = (iso, emision) => {
            if (!iso) return 'Sin emisión';
            if (iso < '1900-03-01') return emision || fechaResumen(iso);
            const hora = emision?.split(' ')[1];
            const formato = entreEntradas && emision && !hora ? 'dd/mm/yyyy" Sin hora"' : 'dd/mm/yyyy';
            return { t: 'd', v: new Date(`${iso}T${hora || '00:00'}`), z: hora ? 'dd/mm/yyyy hh:mm' : formato };
        };
        const registroExcel = (registro) => {
            const partes = /^(\d{2})\/(\d{2})\/(\d{4}) \d{2}:\d{2}$/.exec(registro);
            if (!partes) return registro;
            const [, dia, mes, anio] = partes;
            return fechaExcel([anio, mes, dia].join('-'), registro);
        };
        const cantidadExcel = (cantidad, conSigno = false) => ({
            t: 'n', v: cantidad / 1000, z: conSigno ? '"+ "#,##0.000;[Red]"- "#,##0.000;0.000' : '#,##0.000'
        });
        const importeExcel = (monto, formato = '"S/ "#,##0.00') => ({ t: 'n', v: monto / 10000, z: formato });
        const valoresExcel = (grupo, formato = '"S/ "#,##0.0000') => [
            cantidadExcel(grupo.cantidad), importeExcel(grupo.monto, formato)
        ];

        const resumen = filasResumenMensual(secciones).map(({ texto, clase, grupo }) => {
            if (!grupo) return [texto];
            return [
                clase === 'diario' ? fechaExcel(grupo.fechaEmision) : texto,
                tipoResumen[grupo.tipo], ...etiquetasResumen(grupo, porClasificacion),
                grupo.numeroMovimientos, ...valoresExcel(grupo)
            ];
        });
        agregarHoja('Resumen', columnasResumenEmision(porClasificacion), resumen);

        // Una fila por movimiento para poder filtrar y sumar sin duplicar subtotales.
        const columnasDetalle = [
            'Fecha de emisión', 'Fecha y hora de registro', 'Mov.', 'Tipo', 'Producto',
            ...(porClasificacion ? ['Clasificación'] : []),
            'Und.', 'Nota', 'Grifo', 'Placa', ...(porDuenos ? ['Dueño'] : []), 'Observación', 'Cantidad', 'Importe (S/)',
            ...(entreEntradas ? ['Período', 'Cantidad neta'] : []), ...dateCheckHeaders
        ];
        const filas = entreEntradas || grupos.flatMap((grupo) =>
            grupo.movimientos.slice().sort((a, b) => a.id - b.id).map((mov) => ({ mov })));
        const detalle = filas.filter((fila) => fila.mov).map(({ mov, periodo, neto }) => [
            fechaExcel(mov.fechaEmision, mov.emision), registroExcel(mov.registro),
            mov.id, tipoResumen[mov.tipo], ...etiquetasResumen(mov, porClasificacion),
            mov.nota, mov.grifo, mov.placa, ...(porDuenos ? [mov.dueno || 'Sin dueño'] : []),
            mov.observacion, ...valoresExcel(mov), ...(entreEntradas ? [periodo, cantidadExcel(neto, true)] : []),
            ...mov.dateChecks
        ]);
        agregarHoja('Detalle', columnasDetalle, detalle, true, entreEntradas
            ? `Cantidad neta por movimiento. Las entradas suman y todas las salidas seleccionadas restan. ${kardex.orden}`
            : '');

        if (entreEntradas) {
            const cierres = filas.filter((fila) => fila.cierre);
            const clases = [...new Set(cierres.flatMap(({ cierre }) => [...cierre.porClase.keys()]))]
                .sort((a, b) => a.localeCompare(b, 'es-PE'));
            const etiquetas = clases.map(etiquetaSalida);
            const colores = new Map();
            for (const [clase, color] of [['CORRECTO', '[Color10]'], ['DEVOLUCIÓN', '[Red]'], ['NO HAY SIGUIENTE CORRELATIVO', '[Color53]']]) {
                const etiqueta = etiquetaSalida(clase);
                colores.set(etiqueta, color);
                colores.set(`N.º ${etiqueta}`, color);
                colores.set(`${etiqueta} (S/)`, color);
            }
            const columnas = [
                'Período', 'Factura', 'Desde', 'Und.', 'Saldo inicial', 'Entrada', 'Total de salidas', 'Diferencia', 'Saldo final',
                ...etiquetas, 'Hasta (excl.)', 'Producto', 'Grifo', 'N.º entradas',
                ...etiquetas.map((nombre) => `N.º ${nombre}`), 'N.º total de salidas', 'Salidas sin hora',
                'Entrada (S/)', ...etiquetas.map((nombre) => `${nombre} (S/)`), 'Total de salidas (S/)'
            ];
            const saldoExcel = (valor) => valor === null ? null : {
                ...cantidadExcel(valor), z: '#,##0.000;[Red]-#,##0.000;0.000'
            };
            const fechaCorte = mov => modo === 'registro' ? registroExcel(mov.registro) : fechaExcel(mov.fechaEmision, mov.emision);
            const periodos = cierres.map(({ cierre, siguiente }) => {
                const { nombre, inicio, entradas, salidas, porClase, referencia, diferencia, sinHora } = cierre;
                const desglose = clases.map((clase) => porClase.get(clase));
                const hasta = siguiente ? fechaCorte(siguiente) : 'Fin del reporte';
                return [
                    nombre, inicio?.factura || null, inicio ? fechaCorte(inicio) : null, referencia.unidad,
                    saldoExcel(cierre.saldoInicial), cantidadExcel(entradas.cantidad), cantidadExcel(salidas.cantidad),
                    cantidadExcel(diferencia, true), saldoExcel(cierre.saldoFinal),
                    ...desglose.map((grupo) => cantidadExcel(grupo?.cantidad ?? 0)),
                    referencia.fechaEmision ? hasta : null, referencia.producto, referencia.grifo,
                    entradas.numeroMovimientos, ...desglose.map((grupo) => grupo?.numeroMovimientos ?? 0),
                    salidas.numeroMovimientos, sinHora, importeExcel(entradas.monto),
                    ...desglose.map((grupo) => importeExcel(grupo?.monto ?? 0)), importeExcel(salidas.monto)
                ];
            });
            const notaCorte = modo === 'registro' ? ' Desde y Hasta indican el registro de los abastecimientos que delimitan el período.' : '';
            agregarHoja('Por período', columnas, periodos, true,
                `Saldo final = saldo inicial + entradas − salidas. ${notaApertura} Solo se acumulan movimientos visibles con fecha de emisión.${notaCorte}`, colores);
        }

        if (porDuenos) {
            const duenos = consolidadoDuenos.map(({ etiquetas, grupo }) => [
                ...etiquetas, grupo.numeroMovimientos, ...valoresExcel(grupo, '"S/ "#,##0.00')
            ]);
            agregarHoja('Consolidado por dueño', columnasDuenos(porClasificacion), duenos);
        }
        writeFile(libro, `${nombreResumenEmision(modo)}.xlsx`, { compression: true });
    };

    const cantidadPeriodo = valor => valor === null ? '—' : formatoCantidad.format(valor / 1000);

    const agregar = (padre, tag, texto, clase = '') => {
        const nodo = document.createElement(tag);
        if (clase) nodo.className = clase;
        nodo.textContent = texto;
        padre.append(nodo);
        return nodo;
    };

    const mostrarTotalesKardex = (destino, cuenta) => {
        const { referencia, inicial, entradas, salidas, final } = cuenta;
        const bloque = agregar(destino, 'div', '', 'comb-kardex-cuenta');
        const producto = agregar(bloque, 'div', referencia.producto);
        marcarProducto(producto, referencia);
        agregar(producto, 'small', referencia.grifo);
        for (const [titulo, valor, clase] of [
            ['Saldo inicial', inicial, ''], ['Entradas', entradas, 'es-entrada'],
            ['Salidas', salidas, 'es-salida'], ['Saldo final', final, 'comb-kardex-final']
        ]) {
            const dato = agregar(bloque, 'div', titulo, clase);
            agregar(dato, 'strong', `${cantidadPeriodo(valor)} ${referencia.unidad}`, valor < 0 ? 'es-salida' : '');
        }
    };

    const mostrarMovimiento = (fila, mov, saldo, variasCuentas, modo) => {
        const entrada = mov.tipo === 'ENTRADA';
        fila.className = entrada ? 'comb-kardex-entrada' : 'comb-kardex-salida';
        marcarProducto(fila, mov);
        const porRegistro = modo === 'registro';
        const [diaRegistro, horaRegistro] = mov.registro.split(' ');
        const fecha = agregar(fila, 'td', porRegistro ? diaRegistro : fechaResumen(mov.fechaEmision));
        if (porRegistro || mov.fechaEmision) {
            const hora = porRegistro ? horaRegistro : horaEmision(mov);
            agregar(fecha, 'small', hora || 'Sin hora', hora ? '' : 'es-sin-hora');
        }
        const movimiento = agregar(fila, 'td', '', 'comb-kardex-mov');
        agregar(movimiento, 'strong', `${tipoResumen[mov.tipo]} #${mov.id}`, entrada ? 'es-entrada' : 'es-salida');
        agregar(movimiento, 'small', mov.nota);
        const ref = fila.insertCell();
        const otraFecha = porRegistro ? (mov.fechaEmision ? fechaLimite(mov) : 'Sin emisión') : mov.registro;
        agregar(ref, 'small', `${porRegistro ? 'Emisión' : 'Registro'} · ${otraFecha}`);
        if (variasCuentas) agregar(ref, 'small', `${mov.producto} · ${mov.grifo} · ${mov.unidad}`, 'comb-kardex-producto');
        if (mov.placa && !['-', '—'].includes(mov.placa)) agregar(ref, 'strong', mov.placa + ' · ');
        if (mov.factura) {
            agregar(ref, 'strong', mov.factura);
            agregar(ref, 'small', mov.observacion.replace(patronFactura, '').trim());
        } else {
            mov.observacion.split(patronObservacionPdf).forEach((parte, i) => {
                if (i % 2) agregar(ref, 'strong', parte, patronVdc.test(parte) ? '' : 'es-salida');
                else ref.append(parte);
            });
        }
        const cantidad = cantidadPeriodo(mov.cantidad);
        agregar(fila, 'td', entrada ? cantidad : '', 'stock-num es-entrada');
        agregar(fila, 'td', entrada ? '' : cantidad, 'stock-num es-salida');
        agregar(fila, 'td', cantidadPeriodo(saldo), saldo < 0 ? 'stock-num es-salida' : 'stock-num');
        agregar(fila, 'td', formatoSoles.format(mov.monto / 10000), 'stock-num');
    };

    const mostrarCierre = (destino, cierre, titulo) => {
        const { referencia, entradas, salidas, porClase, sinHora, saldoInicial, diferencia, saldoFinal } = cierre;
        const unidad = referencia.unidad;
        const contenedor = agregar(destino, 'div', '', 'comb-periodo-tabla');
        const tabla = agregar(contenedor, 'table', '', 'comb-periodo-conceptos');
        tabla.setAttribute('aria-label', titulo);
        const cabecera = tabla.createTHead().insertRow();
        for (const columna of ['Concepto', `Cantidad (${unidad})`, 'Movimientos', 'Importe']) {
            agregar(cabecera, 'th', columna).scope = 'col';
        }
        const conceptos = tabla.createTBody();
        const concepto = (texto, grupo, clase) => {
            const fila = conceptos.insertRow();
            fila.className = clase;
            agregar(fila, 'td', texto);
            agregar(fila.insertCell(), 'span', cantidadPeriodo(grupo.cantidad));
            const esSaldo = grupo.numeroMovimientos === undefined;
            agregar(fila.insertCell(), 'span', esSaldo ? '' : formatoMovimientos.format(grupo.numeroMovimientos));
            agregar(fila, 'td', esSaldo ? '' : formatoSoles.format(grupo.monto / 10000));
        };
        if (saldoInicial !== null) concepto('Saldo inicial', { cantidad: saldoInicial }, saldoInicial < 0 ? 'es-salida' : '');
        concepto(entradas.numeroMovimientos > 1 ? '+ Entradas' : '+ Entrada', entradas, 'es-entrada');
        concepto('− Total de salidas' + (sinHora ? ` (${sinHora} sin hora)` : ''), salidas, 'es-salida');
        for (const clase of [...porClase.keys()].sort((a, b) => a.localeCompare(b, 'es-PE'))) {
            concepto(etiquetaSalida(clase), porClase.get(clase), 'es-salida es-desglose');
        }
        const pie = agregar(destino, 'div', '', 'comb-periodo-saldos');
        const saldo = (etiqueta, valor, signo = '') => {
            const bloque = agregar(pie, 'div', etiqueta);
            agregar(bloque, 'strong', `${signo}${cantidadPeriodo(valor)} ${unidad}`, valor < 0 ? 'es-salida' : '');
        };
        if (saldoInicial !== null) {
            saldo('Saldo inicial', saldoInicial);
            agregar(pie, 'span', '+');
        }
        saldo('Diferencia del período', diferencia, diferencia > 0 ? '+' : '');
        if (saldoFinal !== null) {
            agregar(pie, 'span', '=');
            saldo('Saldo final', saldoFinal);
        } else {
            agregar(pie, 'div', 'Sin emisión · Fuera del saldo acumulado');
        }
    };

    const initResumenEmision = () => {
        const dialog = document.querySelector('[data-comb-resumen]');
        const botones = document.querySelectorAll('[data-comb-resumen-open]');
        if (!dialog || !botones.length) return;
        prepararColoresProducto();
        const titulo = dialog.querySelector('#combResumenTitle');
        const criterio = dialog.querySelector('[data-comb-criterio]');
        const diario = dialog.querySelector('[data-comb-resumen-diario]');
        let botonActivo;
        let modo;
        const tipo = dialog.querySelector('[data-comb-resumen-tipo]');
        const producto = dialog.querySelector('[data-comb-resumen-producto]');
        const filtroClasificacion = dialog.querySelector('[data-comb-resumen-clasificaciones]');
        const opcionesClasificacion = filtroClasificacion.querySelector('[data-comb-resumen-clasificaciones-opciones]');
        const columnasClasificacion = dialog.querySelectorAll('[data-comb-resumen-clasificacion-col]');
        const pdf = dialog.querySelector('[data-comb-resumen-pdf]');
        const excel = dialog.querySelector('[data-comb-resumen-excel]');
        const totalesSaldos = dialog.querySelector('[data-comb-kardex-totales]');
        const panelSaldos = dialog.querySelector('[data-comb-resumen-saldos]');
        const tablaSaldos = panelSaldos.querySelector('tbody');
        const columnasSaldos = panelSaldos.querySelectorAll('thead th');
        const status = dialog.querySelector('[data-comb-resumen-status]');
        const error = dialog.querySelector('[data-comb-resumen-error]');
        const paneles = Array.from(dialog.querySelectorAll('[data-comb-resumen-panel]'));
        const panelDuenos = dialog.querySelector('[data-comb-resumen-duenos]');
        const tablaDuenos = panelDuenos.querySelector('tbody');
        let movimientos = [];
        let grupos = [];
        let secciones = [];
        let consolidadoDuenos = [];
        let entreEntradas = [];
        let porClasificacion = false;
        let exportando = false;

        const clasificacionesMarcadas = () => Array.from(opcionesClasificacion.querySelectorAll('input:checked'), (input) => input.value);
        const filtrosModal = () => [
            tipo.selectedOptions[0].text, producto.selectedOptions[0].text,
            porClasificacion ? `Clasificación: ${clasificacionesMarcadas().join(', ') || 'Ninguna'}` : ''
        ].filter(Boolean);
        const actualizarBotones = () => {
            pdf.disabled = excel.disabled = exportando || !grupos.length;
        };

        const buscarPeriodo = dialog.querySelector('[data-comb-buscar-periodo]');
        const contador = (panel, texto) => { panel.querySelector('.comb-resumen-cuenta').textContent = texto; };
        const claveBusqueda = valor => normalize(valor).replace(/[\s-]+/g, '');
        const periodos = [];
        const filtrarPeriodos = () => {
            const busqueda = claveBusqueda(buscarPeriodo.value);
            let visibles = 0;
            let negativos = 0;
            for (const { filas, indice, negativo } of periodos) {
                const coincide = indice.includes(busqueda);
                for (const fila of filas) fila.hidden = !coincide;
                if (coincide) {
                    visibles++;
                    if (negativo) negativos++;
                }
            }
            const total = periodos.length;
            const conteo = `${busqueda ? visibles + ' de ' : ''}${total} ${total === 1 ? 'período' : 'períodos'}`;
            contador(panelSaldos, `${conteo} · ${negativos} ${negativos === 1 ? 'cierre negativo' : 'cierres negativos'}`);
            panelSaldos.querySelector('.comb-periodos-vacio').hidden = visibles > 0;
            panelSaldos.querySelector('.comb-kardex-scroll').scrollTop = 0;
        };
        buscarPeriodo.addEventListener('input', filtrarPeriodos);

        const renderSaldos = () => {
            entreEntradas = diario.checked ? null : prepararDetalleEntreEntradas(grupos, modo);
            panelSaldos.hidden = diario.checked;
            tablaSaldos.replaceChildren();
            totalesSaldos.replaceChildren();
            periodos.length = 0;
            if (diario.checked) return;

            // Conservar la secuencia del reporte incluso si se intercalan distintos grifos.
            const cuentas = new Map();
            const porMovimiento = new Map();
            for (const { cierre } of entreEntradas) {
                if (!cierre) continue;
                const { nombre, referencia, saldoInicial, entradas, salidas, saldoFinal } = cierre;
                if (saldoInicial !== null) {
                    const clave = JSON.stringify([referencia.productoId, referencia.unidad, referencia.grifoId || referencia.grifo]);
                    if (!cuentas.has(clave)) {
                        cuentas.set(clave, { referencia, inicial: saldoInicial, entradas: 0, salidas: 0 });
                    }
                    const cuenta = cuentas.get(clave);
                    cuenta.entradas += entradas.cantidad;
                    cuenta.salidas += salidas.cantidad;
                    cuenta.final = saldoFinal;
                }
                const indice = claveBusqueda([nombre, referencia.producto, referencia.grifo,
                    ...cierre.movimientos.map(m => [m.id, m.emision, m.registro, m.nota, m.placa, m.observacion].join('|'))
                ].join('|'));
                const periodo = { filas: [], indice, saldo: saldoInicial, negativo: saldoFinal < 0 };
                periodos.push(periodo);
                for (const mov of cierre.movimientos) porMovimiento.set(mov, periodo);
            }
            const ordenadas = [...cuentas.values()].sort((a, b) =>
                a.referencia.producto.localeCompare(b.referencia.producto, 'es-PE')
                || a.referencia.grifo.localeCompare(b.referencia.grifo, 'es-PE'));
            for (const cuenta of ordenadas) mostrarTotalesKardex(totalesSaldos, cuenta);

            const filas = document.createDocumentFragment();
            for (const { mov, neto, cierre, marcaFin } of filasKardex(entreEntradas)) {
                const periodo = porMovimiento.get(mov || cierre.referencia);
                const fila = agregar(filas, 'tr', '');
                periodo.filas.push(fila);
                if (mov) {
                    if (periodo.saldo !== null) periodo.saldo += neto;
                    mostrarMovimiento(fila, mov, periodo.saldo, cuentas.size > 1 || periodo.saldo === null, modo);
                    for (const i of [3, 4, 5]) fila.cells[i].dataset.columna = columnasSaldos[i].textContent;
                    continue;
                }
                const celda = fila.insertCell();
                celda.colSpan = columnasSaldos.length;
                const detalle = agregar(celda, 'details', '', 'comb-periodo-detalle');
                const { inicio, nombre, referencia, saldoFinal } = cierre;
                const titulo = inicio
                    ? `Cierre de la entrada #${inicio.id}${inicio.factura ? ' · ' + inicio.factura : ''}`
                    : nombre;
                const resumen = agregar(detalle, 'summary', '');
                marcarProducto(resumen, referencia);
                const etiqueta = agregar(resumen, 'strong', tituloCierre(referencia, titulo, marcaFin));
                if (cuentas.size > 1 || saldoFinal === null) {
                    agregar(etiqueta, 'small', `${referencia.producto} · ${referencia.grifo}`);
                }
                const saldo = saldoFinal === null ? 'Fuera del saldo acumulado' : `Saldo final  ${cantidadPeriodo(saldoFinal)} ${referencia.unidad}`;
                agregar(resumen, 'span', saldo, saldoFinal < 0 ? 'es-salida' : '');
                detalle.addEventListener('toggle', () => {
                    if (!detalle.open) return;
                    if (detalle.childElementCount === 1) mostrarCierre(detalle, cierre, titulo);
                    detalle.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                });
            }
            tablaSaldos.append(filas);
            filtrarPeriodos();
        };

        const prepararPaneles = () => {
            titulo.textContent = diario.checked ? 'Resumen diario por emisión' : `Saldos por emisión · ${modosKardex[modo].titulo}`;
            criterio.hidden = diario.checked;
            panelSaldos.open = !diario.checked;
            for (const panel of paneles) {
                panel.open = diario.checked || panel.dataset.combResumenPanel === (tipo.value === 'SALIDA' ? 'SALIDA' : 'ENTRADA');
            }
            panelDuenos.open = false;
            buscarPeriodo.value = '';
        };

        const render = () => {
            criterio.querySelector('[data-comb-seleccion]').textContent = filtrosModal().join(' · ');
            const marcadas = new Set(clasificacionesMarcadas());
            const seleccion = movimientos.filter((mov) =>
                (tipo.value === 'TODOS' || mov.tipo === tipo.value)
                && (producto.value === 'TODOS' || mov.productoId === producto.value)
                && (!porClasificacion || marcadas.has(mov.clasificacion)));
            grupos = agruparResumen(seleccion, porClasificacion);
            secciones = prepararResumenMensual(grupos, porClasificacion);
            renderSaldos();
            const numeroColumnas = porClasificacion ? 7 : 6;
            for (const panel of paneles) {
                const tipoPanel = panel.dataset.combResumenPanel;
                panel.hidden = tipo.value !== 'TODOS' && tipo.value !== tipoPanel;
                const tbody = panel.querySelector('tbody');
                tbody.replaceChildren();
                if (panel.hidden) continue;
                contador(panel, textoMovimientos(seleccion.filter(mov => mov.tipo === tipoPanel).length));
                filasResumenMensual(secciones, tipoPanel).forEach(({ texto, clase, grupo }) => {
                    const fila = tbody.insertRow();
                    fila.className = `comb-resumen-fila--${clase}`;
                    if (!grupo) {
                        const cell = fila.insertCell();
                        cell.colSpan = numeroColumnas;
                        cell.textContent = texto;
                        return;
                    }
                    [texto, ...celdasResumen(grupo, porClasificacion)]
                        .forEach((texto, index) => {
                            const cell = fila.insertCell();
                            cell.textContent = texto;
                            if (clase === 'diario' && index === 1) marcarProducto(cell, grupo);
                            if (index >= numeroColumnas - 3) cell.className = 'stock-num';
                        });
                });
                if (!tbody.rows.length) {
                    const cell = tbody.insertRow().insertCell();
                    cell.colSpan = numeroColumnas;
                    cell.textContent = 'Sin movimientos para estos filtros.';
                }
            }
            consolidadoDuenos = panelDuenos.hidden ? [] : filasConsolidadoDuenos(seleccion, porClasificacion);
            if (!panelDuenos.hidden) {
                contador(panelDuenos, textoMovimientos(seleccion.length));
                tablaDuenos.replaceChildren();
                for (const registro of consolidadoDuenos) {
                    const fila = tablaDuenos.insertRow();
                    if (registro.clase) fila.className = `comb-resumen-fila--${registro.clase}`;
                    const celdas = celdasDueno(registro);
                    celdas.forEach((texto, index) => {
                        const cell = fila.insertCell();
                        cell.textContent = texto;
                        if (index >= celdas.length - 3) cell.className = 'stock-num';
                    });
                }
                if (!consolidadoDuenos.length) {
                    const cell = tablaDuenos.insertRow().insertCell();
                    cell.colSpan = porClasificacion ? 5 : 4;
                    cell.textContent = 'Sin movimientos para estos filtros.';
                }
            }
            status.textContent = textoMovimientos(seleccion.length);
            actualizarBotones();
            error.hidden = true;
        };

        const abrirResumen = (boton) => {
            const cambioDeKardex = modo && modo !== boton.dataset.combResumenOpen;
            botonActivo = boton;
            modo = boton.dataset.combResumenOpen;
            const kardex = modosKardex[modo];
            diario.checked = false;
            panelSaldos.querySelector('[data-comb-kardex-titulo]').textContent = kardex.titulo;
            columnasSaldos[0].textContent = modo === 'registro' ? 'Registro' : 'Emisión';
            criterio.querySelector('details').open = false;
            criterio.querySelector('[data-comb-orden]').textContent = kardex.orden;
            const [emision, ...otros] = reportFilters();
            criterio.querySelector('[data-comb-rangos]').textContent = [report.period, emision].filter(Boolean).join(' · ');
            criterio.querySelector('[data-comb-filtros]').textContent = [...otros, searchInput?.value.trim()].filter(Boolean).join(' · ');
            criterio.querySelector('[data-comb-apertura]').textContent =
                `${notaApertura} Ambos kardex acumulan los movimientos visibles con fecha de emisión.`;
            panelDuenos.hidden = !showOwners?.checked;
            const visibles = movimientosResumen(!panelDuenos.hidden);
            // Al comparar órdenes, conservar los filtros solo si sigue visible el mismo historial.
            const conservar = cambioDeKardex && visibles.length === movimientos.length
                && visibles.every((mov, i) => mov.id === movimientos[i].id);
            const productoAnterior = producto.value;
            const clasesAnteriores = conservar && porClasificacion ? new Set(clasificacionesMarcadas()) : null;
            movimientos = visibles;
            porClasificacion = Boolean(showClassification?.checked);
            filtroClasificacion.hidden = !porClasificacion;
            dialog.classList.toggle('comb-resumen-dialog--clasificacion', porClasificacion);
            columnasClasificacion.forEach((columna) => { columna.hidden = !porClasificacion; });
            opcionesClasificacion.replaceChildren();
            if (porClasificacion) {
                const categorias = Array.from(new Set(movimientos.map((mov) => mov.clasificacion)))
                    .sort((a, b) => a.localeCompare(b, 'es-PE'));
                for (const categoria of categorias) {
                    const label = document.createElement('label');
                    const input = document.createElement('input');
                    input.type = 'checkbox';
                    input.value = categoria;
                    input.checked = clasesAnteriores ? clasesAnteriores.has(categoria) : true;
                    label.append(input, categoria);
                    opcionesClasificacion.append(label);
                }
                if (!categorias.length) opcionesClasificacion.textContent = 'No hay clasificaciones disponibles.';
            }
            const productos = new Map(movimientos.map((mov) => [mov.productoId, mov.producto]));
            producto.replaceChildren(new Option('Todos los productos', 'TODOS'));
            Array.from(productos).sort((a, b) => a[1].localeCompare(b[1], 'es-PE'))
                .forEach(([id, label]) => producto.add(new Option(label, id)));
            if (conservar) {
                producto.value = productoAnterior;
            } else {
                const tiposVisibles = new Set(movimientos.map((mov) => mov.tipo));
                tipo.value = tiposVisibles.size === 1 ? movimientos[0].tipo : 'TODOS';
                producto.value = productos.size === 1 ? movimientos[0].productoId : 'TODOS';
            }
            prepararPaneles();
            render();
            dialog.showModal();
            dialog.scrollTop = 0;
            tipo.focus({ preventScroll: true });
        };
        botones.forEach(boton => boton.addEventListener('click', () => abrirResumen(boton)));
        const close = () => {
            dialog.close();
            botonActivo.focus({ preventScroll: true });
        };
        dialog.querySelector('[data-comb-resumen-close]').addEventListener('click', close);
        dialog.addEventListener('cancel', (event) => {
            event.preventDefault();
            close();
        });
        tipo.addEventListener('change', () => {
            for (const panel of paneles) {
                if (panel.dataset.combResumenPanel === tipo.value || (tipo.value === 'TODOS' && panel.hidden)) {
                    panel.open = true;
                }
            }
            render();
        });
        producto.addEventListener('change', render);
        opcionesClasificacion.addEventListener('change', render);
        diario.addEventListener('change', () => {
            prepararPaneles();
            renderSaldos();
        });
        const exportar = async (formato) => {
            if (!grupos.length || exportando) return;
            error.hidden = true;
            const esExcel = formato === 'Excel';
            const disponible = esExcel ? window.XLSX : window.N360PDF && window.jspdf?.jsPDF;
            if (!disponible) {
                error.textContent = `No se pudo cargar el generador ${formato}.`;
                error.hidden = false;
                return;
            }
            const filtros = [
                ...filtrosModal(), report.period, ...reportFilters(), searchInput?.value.trim()
            ].filter(Boolean).join(' | ');
            const alcance = dialog.querySelector('[data-comb-resumen-limit]')
                ? 'Movimientos visibles del historial · Límite de 3 000 filas alcanzado.'
                : 'Movimientos visibles del historial';
            exportando = true;
            actualizarBotones();
            try {
                const generar = esExcel ? exportResumenExcel : exportResumenPdf;
                await generar(grupos, secciones, {
                    modo: diario.checked ? null : modo, filtros, alcance, porClasificacion, consolidadoDuenos, entreEntradas
                });
            } catch (exception) {
                console.error(exception);
                error.textContent = `No se pudo generar el ${formato} del resumen.`;
                error.hidden = false;
            } finally {
                exportando = false;
                actualizarBotones();
            }
        };
        pdf.addEventListener('click', () => exportar('PDF'));
        excel.addEventListener('click', () => exportar('Excel'));
    };

    const exportPdf = async () => {
        const payload = getTablePayload();
        if (!payload.body.length) {
            toast('No hay registros visibles para exportar.', 'warning');
            return;
        }

        if (!window.N360PDF || !window.jspdf || !window.jspdf.jsPDF) {
            toast('No se pudo cargar el generador PDF.', 'danger');
            return;
        }

        try {
            const filters = reportFilters().join(' | ');
            const doc = await window.N360PDF.createDocument({
                orientation: 'landscape',
                title: report.title || 'HISTORIAL DE COMBUSTIBLE',
                secondTitle: report.subtitle || 'Movimientos operativos',
                description: 'Reporte de movimientos de combustible con columnas equivalentes al sistema de escritorio.',
                docCode: report.docCode || 'COM_RPT_HIST_COMB',
                userName: report.generatedBy || '',
                dni: report.dni || '',
                logoLeft: report.logoLeft,
                logoRight: report.logoRight,
                useCover: false,
                content: function (doc) {
                    const left = 12.7;
                    const right = 12.7;
                    const width = doc.internal.pageSize.getWidth() - left - right;
                    const y = 34;

                    drawFilters(doc, left, y, width, `Periodo: ${report.period || '-'} | ${filters || '-'}`);

                    const ownersVisible = payload.columns.includes(8);
                    const classificationVisible = payload.columns.includes(14);
                    const columnWidths = classificationVisible
                        ? (ownersVisible
                            ? [8, 20, 14, 16, 22, 27, 7, 20, 22, 15, 14, 16, 21, 25, 24]
                            : [9, 21, 15, 18, 24, 31, 8, 21, 0, 16, 15, 17, 22, 28, 26])
                        : (ownersVisible
                            ? [9, 21, 15, 18, 24, 31, 8, 21, 24, 16, 15, 17, 22, 30, 0]
                            : [10, 22, 16, 20, 28, 38, 9, 22, 0, 17, 16, 18, 23, 32, 0]);
                    const columnStyles = Object.fromEntries(payload.columns.map((column, index) => [index, {
                        cellWidth: columnWidths[column],
                        ...([9, 10, 11].includes(column) ? { halign: 'right' } : {})
                    }]));

                    doc.autoTable({
                        head: [payload.head],
                        body: getPdfRows(payload),
                        startY: y + 25,
                        margin: { left, right, top: 32, bottom: 22 },
                        tableWidth: 'wrap',
                        rowPageBreak: 'avoid',
                        styles: {
                            fontSize: 6.25,
                            cellPadding: 1.05,
                            overflow: 'linebreak',
                            valign: 'middle',
                            lineColor: [0, 0, 0],
                            lineWidth: 0.08
                        },
                        headStyles: {
                            fillColor: [44, 62, 80],
                            textColor: 255,
                            fontStyle: 'bold',
                            halign: 'center'
                        },
                        bodyStyles: {
                            textColor: [17, 24, 39]
                        },
                        alternateRowStyles: { fillColor: [249, 251, 253] },
                        columnStyles,
                        didParseCell: function (data) {
                            if (data.section !== 'body') return;
                            const column = payload.columns[data.column.index];
                            if ([9, 10, 11].includes(column)) data.cell.styles.halign = 'right';
                            if (column !== 2) return;
                            const value = String(data.cell.raw || '').toLowerCase();
                            if (value.includes('entrada')) data.cell.styles.textColor = [8, 118, 79];
                            if (value.includes('salida')) data.cell.styles.textColor = [184, 50, 39];
                            if (value.includes('inventariado')) data.cell.styles.textColor = [17, 108, 164];
                            data.cell.styles.fontStyle = 'bold';
                        }
                    });
                }
            });

            doc.save(`${report.fileBase || 'Movimientos_Combustible'}.pdf`);
        } catch (error) {
            console.error(error);
            toast('No se pudo generar el PDF.', 'danger');
        }
    };

    const exportExcel = () => {
        const selectedRows = visibleRows();
        const payload = getTablePayload(selectedRows);
        if (!payload.body.length) {
            toast('No hay registros visibles para exportar.', 'warning');
            return;
        }

        if (!window.XLSX) {
            toast('No se pudo cargar el exportador Excel.', 'danger');
            return;
        }

        if (dateCheckHeaders.length) {
            payload.head.push(...dateCheckHeaders);
            selectedRows.forEach((row, i) => payload.body[i].push(...dateCheckValues(row)));
        }
        const sheetRows = [
            [report.title || 'HISTORIAL DE COMBUSTIBLE'],
            [`Periodo: ${report.period || '-'}`],
            ['Filtros: ' + (reportFilters().join(' | ') || '-')],
            [],
            payload.head,
            ...payload.body
        ];
        const ws = window.XLSX.utils.aoa_to_sheet(sheetRows);
        ws['!cols'] = payload.head.map((head) => ({ wch: Math.max(12, Math.min(32, head.length + 8)) }));
        if (dateCheckHeaders.length) {
            ws['!cols'][payload.head.length - dateCheckHeaders.length].wch = 34;
            ws['!autofilter'] = { ref: window.XLSX.utils.encode_range({
                s: { r: sheetRows.indexOf(payload.head), c: 0 },
                e: { r: sheetRows.length - 1, c: payload.head.length - 1 }
            }) };
        }
        const wb = window.XLSX.utils.book_new();
        window.XLSX.utils.book_append_sheet(wb, ws, 'Historial combustible');
        window.XLSX.writeFile(wb, `${report.fileBase || 'Movimientos_Combustible'}.xlsx`);
    };

    if (datePanel) {
        rows.forEach(updateDateCheck);
        datePanel.addEventListener('change', applySearch);
        dateReset.addEventListener('click', () => {
            dateComparison.value = '';
            datePending.value = '';
            datePanel.dispatchEvent(new Event('change'));
        });
    }
    searchInput?.addEventListener('input', applySearch);
    applySearch();

    const formatPrice4 = (value) => {
        const number = Number(value);
        if (!Number.isFinite(number)) return '-';
        return `S/ ${number.toLocaleString('en-US', {
            minimumFractionDigits: 4,
            maximumFractionDigits: 4
        })}`;
    };

    const updatePriceModal = (modal) => {
        const filter = modal.querySelector('[data-comb-modal-filter]');
        const selected = filter ? filter.value : '__ALL__';
        const rowsModal = Array.from(modal.querySelectorAll('[data-comb-price-row]'));
        const visible = [];

        rowsModal.forEach((row) => {
            const ok = selected === '__ALL__' || row.dataset.product === selected;
            row.style.display = ok ? '' : 'none';
            if (ok) visible.push(row);
        });

        const values = visible
            .map((row) => Number(row.dataset.metricValue))
            .filter((value) => Number.isFinite(value));

        const count = visible.length;
        const min = values.length ? Math.min(...values) : null;
        const max = values.length ? Math.max(...values) : null;
        const avg = values.length ? values.reduce((sum, value) => sum + value, 0) / values.length : null;
        const last = values.length ? values[0] : null;

        const setKpi = (key, value) => {
            const node = modal.querySelector(`[data-modal-kpi="${key}"]`);
            if (!node) return;
            node.textContent = key === 'count'
                ? new Intl.NumberFormat('es-PE').format(value || 0)
                : formatPrice4(value);
        };

        setKpi('count', count);
        setKpi('min', min);
        setKpi('max', max);
        setKpi('avg', avg);
        setKpi('last', last);
    };

    const modalTablePayload = (modal) => {
        const tableModal = modal.querySelector('.comb-modal-table');
        if (!tableModal) return { head: [], body: [] };
        const head = Array.from(tableModal.querySelectorAll('thead th')).map((th) => clean(th.textContent));
        const body = Array.from(tableModal.querySelectorAll('[data-comb-price-row]'))
            .filter((row) => row.style.display !== 'none')
            .map((row) => Array.from(row.children).map((td) => clean(td.textContent)));
        return { head, body };
    };

    const exportModalPdf = async (button) => {
        const modal = document.getElementById(button.dataset.modalId || '');
        if (!modal) return;

        const payload = modalTablePayload(modal);
        if (!payload.body.length) {
            toast('No hay registros visibles para exportar.', 'warning');
            return;
        }

        if (!window.N360PDF || !window.jspdf || !window.jspdf.jsPDF) {
            toast('No se pudo cargar el generador PDF.', 'danger');
            return;
        }

        const title = button.dataset.reportTitle || 'HISTORIAL DE COMBUSTIBLE';
        const docCode = button.dataset.docCode || 'COMB_HIST_AUX';
        const filter = modal.querySelector('[data-comb-modal-filter]');
        const filterText = filter && filter.value !== '__ALL__' ? filter.value : 'Todos los productos';
        const landscape = payload.head.length > 6;

        try {
            const doc = await window.N360PDF.createDocument({
                orientation: landscape ? 'landscape' : 'portrait',
                title,
                secondTitle: 'Combustible',
                description: 'Consulta auxiliar de combustible generada desde el historial operativo.',
                docCode,
                userName: report.generatedBy || '',
                dni: report.dni || '',
                logoLeft: report.logoLeft,
                logoRight: report.logoRight,
                useCover: false,
                content: function (doc) {
                    const left = 12.7;
                    const right = 12.7;
                    const width = doc.internal.pageSize.getWidth() - left - right;
                    const y = 34;

                    drawFilters(doc, left, y, width, `Filtro de producto: ${filterText}`);

                    doc.autoTable({
                        head: [payload.head],
                        body: payload.body,
                        startY: y + 24,
                        margin: { left, right, top: 32, bottom: 22 },
                        styles: {
                            fontSize: landscape ? 6.2 : 7.4,
                            cellPadding: 1.3,
                            overflow: 'linebreak',
                            valign: 'middle',
                            lineColor: [214, 226, 239],
                            lineWidth: 0.12
                        },
                        headStyles: {
                            fillColor: [18, 42, 64],
                            textColor: 255,
                            fontStyle: 'bold',
                            halign: 'center'
                        },
                        alternateRowStyles: { fillColor: [249, 251, 253] },
                        didParseCell: function (data) {
                            if (data.section !== 'body') return;
                            if (data.column.index >= payload.head.length - 3) {
                                data.cell.styles.halign = 'right';
                            }
                        }
                    });
                }
            });

            doc.save(`${docCode}_${new Date().toISOString().slice(0, 19).replace(/[-:T]/g, '')}.pdf`);
        } catch (error) {
            console.error(error);
            toast('No se pudo generar el PDF del modal.', 'danger');
        }
    };

    let activePriceModal = null;

    const removeModalBackdrop = () => {
        document.querySelectorAll('.comb-js-backdrop').forEach((node) => node.remove());
        if (!document.querySelector('.comb-price-modal.show')) {
            document.body.classList.remove('modal-open');
            document.body.style.removeProperty('overflow');
            document.body.style.removeProperty('padding-right');
        }
    };

    const closePriceModal = (modal = activePriceModal) => {
        if (!modal) return;
        modal.classList.remove('show');
        modal.style.display = 'none';
        modal.setAttribute('aria-hidden', 'true');
        modal.removeAttribute('aria-modal');
        modal.removeAttribute('role');
        if (activePriceModal === modal) activePriceModal = null;
        removeModalBackdrop();
    };

    const openPriceModal = (modal) => {
        if (!modal) return;
        if (activePriceModal && activePriceModal !== modal) closePriceModal(activePriceModal);
        activePriceModal = modal;
        updatePriceModal(modal);
        modal.style.display = 'block';
        modal.removeAttribute('aria-hidden');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('role', 'dialog');
        document.body.classList.add('modal-open');
        document.body.style.overflow = 'hidden';
        if (!document.querySelector('.comb-js-backdrop')) {
            const backdrop = document.createElement('div');
            backdrop.className = 'modal-backdrop fade show comb-js-backdrop';
            document.body.appendChild(backdrop);
        }
        modal.classList.add('show');
        const focusTarget = modal.querySelector('[data-comb-modal-filter], button, [href], input, select, textarea');
        if (focusTarget) focusTarget.focus({ preventScroll: true });
    };

    const initPriceModals = () => {
        document.querySelectorAll('.comb-price-modal').forEach((modal) => {
            modal.querySelector('[data-comb-modal-filter]')?.addEventListener('change', () => updatePriceModal(modal));
            modal.querySelectorAll('[data-comb-modal-close]').forEach((button) => {
                button.addEventListener('click', (event) => {
                    event.preventDefault();
                    closePriceModal(modal);
                });
            });
            modal.addEventListener('click', (event) => {
                if (event.target === modal) closePriceModal(modal);
            });
            updatePriceModal(modal);
        });

        document.querySelectorAll('[data-comb-open-modal]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                openPriceModal(document.getElementById(button.dataset.combOpenModal || ''));
            });
        });

        document.querySelectorAll('[data-comb-modal-export-pdf]').forEach((button) => {
            button.addEventListener('click', () => exportModalPdf(button));
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && activePriceModal) closePriceModal(activePriceModal);
        });
    };

    document.querySelector('[data-combustible-export-pdf]')?.addEventListener('click', exportPdf);
    document.querySelector('[data-combustible-export-excel]')?.addEventListener('click', exportExcel);
    hideAdditionalPrice?.addEventListener('change', applyAdditionalPriceVisibility);
    applyAdditionalPriceVisibility();
    showOwners?.addEventListener('change', applyOptionalColumnsVisibility);
    showClassification?.addEventListener('change', applyOptionalColumnsVisibility);
    applyOptionalColumnsVisibility();
    initPriceModals();
    initEmissionEditor();
    initResumenEmision();
    window.N360CombustibleApuntes?.init(filasVisiblesHistorial);
})();
