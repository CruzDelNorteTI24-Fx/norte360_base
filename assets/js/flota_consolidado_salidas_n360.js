(function () {
  const cfg = window.N360_CSB || {};
  const canEdit = cfg.canEdit === true;
  const driverEditStates = new Set(cfg.driverEditStates || []);
  const canEditDrivers = (row) => canEdit && driverEditStates.has(row.dataset.csbDbRevision);
  const canApprove = cfg.canApprove === true;
  const endpoint = cfg.endpoint || 'consolidado_salidas_buses.php';
  const csrf = cfg.csrf || '';
  const report = cfg.report || {};
  const conductores = Array.isArray(cfg.conductores) ? cfg.conductores : [];
  const rows = Array.from(document.querySelectorAll('[data-csb-row]'));
  const visiblePill = document.querySelector('[data-csb-visible-pill]');
  const sortHojaRutaButton = document.querySelector('[data-csb-sort-hojaruta]');
  const originalRowOrder = new Map(rows.map((row, index) => [row, index]));
  let hojaRutaSortActive = false;

  const clean = (value) => String(value || '').replace(/[ \t]+/g, ' ').replace(/\n\s+/g, '\n').trim();
  const compact = (value) => clean(value).replace(/\s+/g, ' ');
  const moneyDate = () => new Date().toISOString().slice(0, 19).replace(/[-:T]/g, '');
  const escapeHtml = (value) => String(value || '').replace(/[&<>"']/g, (char) => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#039;'
  })[char]);

  function showNotice(message, ok) {
    let box = document.querySelector('[data-csb-notice]');
    if (!box) {
      box = document.createElement('div');
      box.dataset.csbNotice = '1';
      box.className = 'csb-notice';
      document.body.appendChild(box);
    }
    box.textContent = message;
    box.classList.toggle('csb-notice--ok', !!ok);
    box.classList.toggle('csb-notice--bad', !ok);
    box.classList.add('is-visible');
    window.clearTimeout(box._csbTimer);
    box._csbTimer = window.setTimeout(() => box.classList.remove('is-visible'), 2800);
  }

  const controlAmountLabels = {
    viaje: 'Viaje',
    cond1: 'Conductor 1',
    cond2: 'Conductor 2'
  };

  function normalizeControlAmount(value) {
    const amount = Number.parseFloat(String(value ?? '').replace(',', '.'));
    return Number.isFinite(amount) && amount > 0 ? amount : 0;
  }

  function rowControlAmounts(row) {
    return {
      viaje: normalizeControlAmount(row.dataset.csbControlViaje),
      cond1: normalizeControlAmount(row.dataset.csbControlCond1),
      cond2: normalizeControlAmount(row.dataset.csbControlCond2)
    };
  }

  function hasControlAmounts(amounts) {
    return Object.values(amounts).some((amount) => normalizeControlAmount(amount) > 0);
  }

  function formatControlAmount(value) {
    return `S/ ${normalizeControlAmount(value).toLocaleString('es-PE', {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2
    })}`;
  }

  function syncControlImpact(row, values) {
    if (!row || row.dataset.csbControlReady !== '1') return;

    const amounts = {
      viaje: normalizeControlAmount(values?.viaje),
      cond1: normalizeControlAmount(values?.cond1),
      cond2: normalizeControlAmount(values?.cond2)
    };
    const hasAmounts = hasControlAmounts(amounts);
    row.dataset.csbControlViaje = String(amounts.viaje);
    row.dataset.csbControlCond1 = String(amounts.cond1);
    row.dataset.csbControlCond2 = String(amounts.cond2);
    row.dataset.csbHasControlAmounts = hasAmounts ? '1' : '0';
    row.classList.toggle('csb-row--control-impact', hasAmounts);

    const impact = row.querySelector('[data-csb-control-impact]');
    if (impact) {
      impact.classList.toggle('csb-control-impact--warn', hasAmounts);
      impact.classList.toggle('csb-control-impact--clear', !hasAmounts);
      impact.classList.remove('csb-control-impact--unavailable');
    }

    const icon = row.querySelector('[data-csb-control-impact-icon]');
    if (icon) {
      icon.className = `bi ${hasAmounts ? 'bi-exclamation-triangle-fill' : 'bi-check-circle-fill'}`;
    }
    const state = row.querySelector('[data-csb-control-impact-state]');
    if (state) state.textContent = hasAmounts ? 'Con importes en control' : 'Sin importes en control';
    const note = row.querySelector('[data-csb-control-impact-note]');
    if (note) note.textContent = hasAmounts ? 'Confirmar antes de anular' : 'Sin impacto sobre montos';

    Object.entries(amounts).forEach(([key, amount]) => {
      const item = row.querySelector(`[data-csb-control-amount="${key}"]`);
      if (!item) return;
      item.classList.toggle('is-set', amount > 0);
      const value = item.querySelector('strong');
      if (value) value.textContent = formatControlAmount(amount);
    });

    const cancelButton = row.querySelector('[data-csb-state-option="ANULADO"]');
    if (cancelButton) {
      cancelButton.title = hasAmounts
        ? 'Anular requiere confirmar los importes registrados en control'
        : 'Marcar como ANULADO';
    }

    const selectedState = String(row.querySelector('[data-csb-field="estado"]')?.value || '').toUpperCase();
    const savedState = String(row.dataset.csbDbRevision || '').toUpperCase();
    row.classList.toggle('csb-row--cancel-selected', hasAmounts && selectedState === 'ANULADO' && savedState !== 'ANULADO');
  }

  async function confirmControlAnnulment(row) {
    const amounts = rowControlAmounts(row);
    if (!hasControlAmounts(amounts)) return true;

    const detail = Object.entries(amounts)
      .filter(([, amount]) => amount > 0)
      .map(([key, amount]) => `${controlAmountLabels[key]}: ${formatControlAmount(amount)}`)
      .join(' | ');
    const message = `Este viaje tiene importes registrados (${detail}). La anulacion cambia su estado en Control de conductores, pero no borra los montos. Confirma solo si ya los revisaste.`;

    if (window.N360Dialog?.confirm) {
      return window.N360Dialog.confirm(message, {
        variant: 'warning',
        title: 'Viaje con importes en control',
        confirmText: 'Anular de todas formas',
        cancelText: 'Volver a revisar'
      });
    }
    return window.confirm(message);
  }

  function updateVisibleCount() {
    const count = rows.filter((row) => !row.hidden).length;
    if (visiblePill) {
      visiblePill.textContent = `${new Intl.NumberFormat('es-PE').format(count)} registros`;
    }
  }

  function currentVisibleRows() {
    return Array.from(document.querySelectorAll('[data-csb-row]'))
      .filter((row) => !row.hidden);
  }

  function activeGroupValue() {
    const active = document.querySelector('[data-csb-group-filter] [data-csb-group].is-active');
    return active?.dataset.csbGroup || '__ALL__';
  }

  function activeGroupLabel() {
    const group = activeGroupValue();
    return group === '__ALL__' ? 'Todos' : compact(group || 'SIN GRUPO');
  }

  function activeAmountValue() {
    const active = document.querySelector('[data-csb-amount-filter] [data-csb-amount].is-active');
    const value = String(active?.dataset.csbAmount || 'ALL').toUpperCase();
    return ['WITH', 'WITHOUT'].includes(value) ? value : 'ALL';
  }

  function activeAmountLabel() {
    const value = activeAmountValue();
    if (value === 'WITH') return 'Con importes';
    if (value === 'WITHOUT') return 'Sin importes';
    return 'Todos';
  }

  function rowMatchesGroup(row, group) {
    if (group === '__ALL__') return true;
    const groups = String(row.dataset.csbGroups || '')
      .split('|')
      .map((item) => item.trim())
      .filter(Boolean);
    return groups.includes(group);
  }

  function updateAmountFilterCounts(group) {
    const wrap = document.querySelector('[data-csb-amount-filter]');
    if (!wrap) return;
    if (wrap.classList.contains('is-disabled')) return;

    const groupRows = rows.filter((row) => rowMatchesGroup(row, group));
    const withAmounts = groupRows.filter((row) => row.dataset.csbHasControlAmounts === '1').length;
    const counters = {
      ALL: groupRows.length,
      WITH: withAmounts,
      WITHOUT: groupRows.length - withAmounts
    };

    Object.entries(counters).forEach(([key, value]) => {
      const counter = wrap.querySelector(`[data-csb-amount-count="${key}"]`);
      if (counter) counter.textContent = new Intl.NumberFormat('es-PE').format(value);
    });
  }

  function applyScreenFilters() {
    const group = activeGroupValue();
    const amount = activeAmountValue();

    rows.forEach((row) => {
      const matchesGroup = rowMatchesGroup(row, group);
      const hasAmounts = row.dataset.csbHasControlAmounts === '1';
      const matchesAmount = amount === 'ALL'
        || (amount === 'WITH' && hasAmounts)
        || (amount === 'WITHOUT' && !hasAmounts);
      row.hidden = !(matchesGroup && matchesAmount);
    });

    updateAmountFilterCounts(group);
    updateVisibleCount();
    syncApproveVisibleButton();
  }

  function rowGroupLabel(row) {
    const active = activeGroupValue();
    if (active && active !== '__ALL__') {
      return compact(active) || 'SIN GRUPO';
    }

    const groups = String(row.dataset.csbGroups || '')
      .split('|')
      .map((item) => compact(item))
      .filter(Boolean);
    return groups[0] || 'SIN GRUPO';
  }

  function formatIsoDate(value) {
    const match = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
    return match ? `${match[3]}/${match[2]}/${match[1]}` : compact(value || '-');
  }

  function rowDriversList(row) {
    return Array.from(row.querySelectorAll('[data-csb-driver-line]'))
      .map((line) => {
        const name = compact(line.querySelector('[data-csb-driver-text]')?.textContent || '');
        return {
          name,
          license: compact(line.dataset.csbDriverLicense || '')
        };
      })
      .filter((driver) => driver.name && driver.name.toLowerCase() !== 'sin conductor asignado');
  }

  function rowDriversText(row) {
    const drivers = rowDriversList(row);
    return drivers.length ? drivers.map((driver) => driver.name).join('\n') : '-';
  }

  function rowRevisionText(row) {
    return compact(
      row.dataset.csbDbRevision
      || row.querySelector('[data-csb-status]')?.textContent
      || row.querySelector('[data-csb-field="estado"]')?.value
      || 'PENDIENTE'
    ).toUpperCase();
  }

  function physicalRouteReviewed(row) {
    const checkbox = row?.querySelector('[data-csb-field="hojaruta_fisica_revisada"]');
    if (cfg.physicalRouteReady !== true || !checkbox) return null;
    return checkbox.checked;
  }

  function physicalRoutePdfCell(value, reviewed) {
    if (reviewed === null) return value;
    return {
      content: value,
      physicalRouteReviewed: reviewed,
      styles: {
        fillColor: reviewed ? [234, 248, 240] : [254, 241, 240],
        cellPadding: { top: 1.25, right: 1.25, bottom: 11, left: 1.25 },
        minCellHeight: 16
      }
    };
  }

  function drawPhysicalRoutePdfCell(doc, data) {
    if (data.section !== 'body' || data.column.index !== 4) return;
    const reviewed = data.cell.raw?.physicalRouteReviewed;
    if (typeof reviewed !== 'boolean') return;

    // El padding inferior reserva el distintivo sin cubrir el numero de hoja.
    const x = data.cell.x + 1.25;
    const y = data.cell.y + data.cell.height - 9.85;
    const width = data.cell.width - 2.5;
    const height = 8.6;
    const boxSize = 2.8;
    const boxX = x + 1.2;
    const boxY = y + (height - boxSize) / 2;
    const textX = boxX + boxSize + 1.2;
    const textWidth = width - (textX - x) - 0.8;

    doc.saveGraphicsState();
    doc.setFillColor(...(reviewed ? [5, 112, 68] : [170, 36, 31]));
    doc.roundedRect(x, y, width, height, 0.8, 0.8, 'F');
    doc.setDrawColor(255, 255, 255);
    doc.setLineWidth(0.3);
    doc.rect(boxX, boxY, boxSize, boxSize, 'S');
    if (reviewed) {
      doc.setLineWidth(0.45);
      doc.line(boxX + 0.5, boxY + 1.4, boxX + 1.1, boxY + 2.1);
      doc.line(boxX + 1.1, boxY + 2.1, boxX + 2.35, boxY + 0.65);
    }
    doc.setTextColor(255, 255, 255);
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(5.6);
    doc.text('HOJA FISICA', textX, y + 3);
    const label = reviewed ? 'REVISADA' : 'NO REVISADA';
    doc.setFontSize(7.2);
    const labelWidth = doc.getTextWidth(label);
    if (labelWidth > textWidth) doc.setFontSize(7.2 * textWidth / labelWidth);
    doc.text(label, textX, y + 6.2);
    doc.restoreGraphicsState();
  }

  function rowRouteReportData(row) {
    return {
      group: rowGroupLabel(row),
      fecha: compact(row.dataset.csbTransferDate || ''),
      hora: compact(row.dataset.csbTransferHour || ''),
      bus: compact(row.dataset.csbReportBus || ''),
      placa: compact(row.dataset.csbReportPlaca || ''),
      eddie: row.dataset.csbReportEddie === '1',
      origen: compact(row.dataset.csbTransferOrigin || ''),
      destino: compact(row.dataset.csbTransferDestination || ''),
      hojaRuta: compact(row.querySelector('[data-csb-field="hojaruta"]')?.value || ''),
      estado: rowRevisionText(row)
    };
  }

  const codeFields = ['hojaruta', 'hojaruta_fisica_codigo'];
  const codeQueue = new Map();
  const codeCache = new Map();
  const codeInFlight = new Set();
  const codeResults = new WeakMap();
  const rowBaselines = new Map();
  let codeTimer = null;
  let bulkMode = false;
  let revisionBusy = false;
  let codeEpoch = 0;

  function hojaRutaKey(value) {
    return compact(value).toLocaleLowerCase('es-PE');
  }

  function codeInput(row, field) {
    return row.querySelector(`[data-csb-field="${field}"]`);
  }

  function setCodeValidation(row, field, mode, info = null) {
    const results = codeResults.get(row) || {};
    results[field] = { key: hojaRutaKey(codeInput(row, field)?.value), mode, info };
    codeResults.set(row, results);
    if (field === 'hojaruta') {
      setHojaRutaValidation(row, mode, info);
      return;
    }
    const input = codeInput(row, field);
    const state = row.querySelector('[data-csb-physical-code-state]');
    input?.classList.toggle('is-duplicate', mode === 'duplicate');
    input?.classList.toggle('is-checking', mode === 'checking');
    input?.setAttribute('aria-invalid', mode === 'duplicate' ? 'true' : 'false');
    if (!state) return;
    state.hidden = mode === 'empty';
    state.classList.toggle('is-duplicate', mode === 'duplicate');
    state.classList.toggle('is-checking', mode === 'checking');
    const ref = duplicateRefLabel(info);
    state.textContent = mode === 'duplicate' ? (ref ? `Codigo repetido en ${ref}` : 'Codigo de hoja fisica repetido')
      : mode === 'checking' ? 'Validando codigo fisico...'
        : mode === 'unique' ? 'Codigo fisico sin duplicados' : 'Pendiente de validacion al guardar';
  }

  function localCodeDuplicate(row, field) {
    const key = hojaRutaKey(codeInput(row, field)?.value);
    return key ? rows.find((other) => other !== row && hojaRutaKey(codeInput(other, field)?.value) === key) : null;
  }

  function validateLocalCode(row, field) {
    const input = codeInput(row, field);
    if (!input || input.disabled || !canEdit) return true;
    const key = hojaRutaKey(input.value);
    if (!key) {
      setCodeValidation(row, field, 'empty');
      return true;
    }
    const duplicate = localCodeDuplicate(row, field);
    if (duplicate) {
      setCodeValidation(row, field, 'duplicate', {
        bus: duplicate.dataset.csbTransferUnit, fecha: duplicate.dataset.csbTransferDate, hora: duplicate.dataset.csbTransferHour
      });
      return false;
    }
    const previous = codeResults.get(row)?.[field];
    if (previous?.key !== key || previous.mode === 'duplicate' && !previous.info?.id) setCodeValidation(row, field, 'pending');
    return true;
  }

  function queueCodeValidation(row, field, immediate = false) {
    const input = codeInput(row, field);
    if (!input || input.disabled || !canEdit || revisionBusy) return;
    const slot = `${row.dataset.csbRow}:${field}`;
    const signature = `${slot}:${hojaRutaKey(input.value)}`;
    if (codeCache.get(slot)?.signature !== signature) codeCache.delete(slot);
    codeQueue.delete(slot);
    if (!validateLocalCode(row, field) || !hojaRutaKey(input.value)) return;
    // Reuse only the most recent result for this row and field; final saves always revalidate.
    const cached = codeCache.get(slot);
    if (cached?.signature === signature) {
      setCodeValidation(row, field, cached.result.duplicada ? 'duplicate' : 'unique', cached.result.duplicado);
      return;
    }
    codeCache.delete(slot);
    if (codeInFlight.has(signature)) return;
    codeQueue.set(slot, { row, field, value: input.value, signature });
    window.clearTimeout(codeTimer);
    codeTimer = window.setTimeout(flushCodeValidation, immediate ? 80 : 550);
  }

  async function flushCodeValidation() {
    if (!codeQueue.size || revisionBusy) return;
    const epoch = codeEpoch;
    const batch = Array.from(codeQueue.values()).slice(0, 300);
    batch.forEach((item) => {
      codeQueue.delete(`${item.row.dataset.csbRow}:${item.field}`);
      codeInFlight.add(item.signature);
      setCodeValidation(item.row, item.field, 'checking');
    });
    const fd = new FormData();
    fd.append('csrf', csrf);
    fd.append('action', 'check_route_codes');
    fd.append('items', JSON.stringify(batch.map((item) => ({ id: item.row.dataset.csbRow, field: item.field, value: item.value }))));
    try {
      const res = await fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
      const json = await res.json();
      if (!json.ok || !Array.isArray(json.data?.results)) throw new Error(json.message || 'No se pudieron validar los codigos.');
      batch.forEach((item) => {
        if (revisionBusy || epoch !== codeEpoch || hojaRutaKey(codeInput(item.row, item.field)?.value) !== hojaRutaKey(item.value)) return;
        const result = json.data.results.find((check) => String(check.id) === item.row.dataset.csbRow && check.field === item.field);
        if (!result) throw new Error('Validacion incompleta.');
        codeCache.set(`${item.row.dataset.csbRow}:${item.field}`, { signature: item.signature, result });
        if (validateLocalCode(item.row, item.field)) setCodeValidation(item.row, item.field, result.duplicada ? 'duplicate' : 'unique', result.duplicado);
      });
    } catch (error) {
      batch.forEach((item) => {
        if (!revisionBusy && epoch === codeEpoch && hojaRutaKey(codeInput(item.row, item.field)?.value) === hojaRutaKey(item.value)) setCodeValidation(item.row, item.field, 'pending');
      });
      showNotice(error.message || 'Los codigos se validaran al guardar.', false);
    } finally {
      batch.forEach((item) => codeInFlight.delete(item.signature));
      if (codeQueue.size && !revisionBusy) codeTimer = window.setTimeout(flushCodeValidation, 80);
    }
  }

  function duplicateRefLabel(info) {
    if (!info) return '';
    const unidad = compact(info.bus || info.placa || '');
    const fechaHora = [compact(info.fecha || ''), compact(info.hora || '')].filter(Boolean).join(' ');
    const ruta = [compact(info.origen || ''), compact(info.destino || '')].filter(Boolean).join(' → ');
    return [unidad, fechaHora, ruta].filter(Boolean).join(' · ') || (info.id ? `viaje #${info.id}` : '');
  }

  function setHojaRutaValidation(row, mode, info = null) {
    const state = row.querySelector('[data-csb-hojaruta-state]');
    const input = row.querySelector('[data-csb-field="hojaruta"]');
    const duplicate = mode === 'duplicate';
    const checking = mode === 'checking';

    row.dataset.csbHojarutaDuplicate = duplicate ? '1' : '0';
    row.classList.toggle('csb-row--hojaruta-duplicate', duplicate);
    row.classList.toggle('csb-row--hojaruta-checking', checking);
    input?.classList.toggle('is-duplicate', duplicate);
    input?.classList.toggle('is-checking', checking);

    if (!state) return;
    const icon = state.querySelector('i');
    const text = state.querySelector('span');
    state.classList.toggle('is-duplicate', duplicate);
    state.classList.toggle('is-checking', checking);

    if (mode === 'duplicate') {
      if (icon) icon.className = 'bi bi-exclamation-triangle-fill';
      if (text) {
        const ref = duplicateRefLabel(info);
        text.textContent = ref ? `Duplicada en ${ref}` : 'Hoja de ruta duplicada';
      }
      return;
    }

    if (mode === 'checking') {
      if (icon) icon.className = 'bi bi-arrow-repeat';
      if (text) text.textContent = 'Validando duplicados...';
      return;
    }

    if (mode === 'unique') {
      if (icon) icon.className = 'bi bi-check-circle-fill';
      if (text) {
        text.textContent = row.dataset.csbHasHojaruta === '1'
          ? 'Hoja de ruta registrada · sin duplicados'
          : 'Sin duplicados detectados';
      }
      return;
    }

    if (icon) icon.className = 'bi bi-circle';
    if (text) text.textContent = mode === 'pending' ? 'Pendiente de validacion al guardar' : 'Sin número de hoja de ruta';
  }

  function rowRevisionPayload(row) {
    const item = { id: row.dataset.csbRow };
    if (canEdit) {
      ['estado', 'comentario', 'correccion', 'hojaruta'].forEach((field) => { item[field] = codeInput(row, field)?.value || ''; });
      if (cfg.physicalRouteReady && codeInput(row, 'hojaruta_fisica_revisada') && !codeInput(row, 'hojaruta_fisica_revisada').disabled) item.hojaruta_fisica_revisada = codeInput(row, 'hojaruta_fisica_revisada').checked ? '1' : '0';
      if (cfg.physicalRouteCodeReady && codeInput(row, 'hojaruta_fisica_codigo') && !codeInput(row, 'hojaruta_fisica_codigo').disabled) item.hojaruta_fisica_codigo = codeInput(row, 'hojaruta_fisica_codigo').value;
    }
    if (canApprove && cfg.officialApprovalReady && codeInput(row, 'aprobado_oficial') && !codeInput(row, 'aprobado_oficial').disabled) item.aprobado_oficial = codeInput(row, 'aprobado_oficial').checked ? '1' : '0';
    return item;
  }

  function dirtyRows() {
    return rows.filter((row) => JSON.stringify(rowRevisionPayload(row)) !== JSON.stringify(rowBaselines.get(row)));
  }

  function visibleUnapprovedRows() {
    if (!canApprove || cfg.officialApprovalReady !== true) return [];
    return currentVisibleRows().filter((row) => {
      const checkbox = codeInput(row, 'aprobado_oficial');
      return checkbox && !checkbox.disabled && !checkbox.checked;
    });
  }

  function syncApproveVisibleButton() {
    const button = document.querySelector('[data-csb-approve-visible]');
    if (button) button.disabled = revisionBusy || !bulkMode || !visibleUnapprovedRows().length;
  }

  function approveVisibleRows() {
    if (revisionBusy || !bulkMode || !canApprove || cfg.officialApprovalReady !== true) return;
    const targets = visibleUnapprovedRows();
    if (!targets.length) return;
    const targetSet = new Set(targets);
    const pendingTotal = rows.filter((row) => {
      const payload = rowRevisionPayload(row);
      if (targetSet.has(row)) payload.aprobado_oficial = '1';
      return JSON.stringify(payload) !== JSON.stringify(rowBaselines.get(row));
    }).length;
    if (pendingTotal > 300) {
      showNotice('El lote superaria 300 viajes modificados. Guarda o cancela los pendientes y ajusta los filtros antes de aprobar visibles.', false);
      return;
    }
    targets.forEach((row) => { codeInput(row, 'aprobado_oficial').checked = true; });
    syncBulkBar();
    showNotice(`${targets.length} ${targets.length === 1 ? 'aprobacion pendiente' : 'aprobaciones pendientes'}.`, true);
  }

  function syncBulkBar() {
    const dirty = dirtyRows();
    rows.forEach((row) => {
      const pending = dirty.includes(row);
      row.classList.toggle('csb-row--dirty', pending);
      row.querySelector('[data-csb-pending]')?.setAttribute('aria-hidden', pending ? 'false' : 'true');
    });
    const bar = document.querySelector('[data-csb-bulk-bar]');
    bar?.classList.toggle('is-bulk', bulkMode);
    const count = document.querySelector('[data-csb-bulk-count]');
    if (count) count.textContent = `${dirty.length} ${dirty.length === 1 ? 'viaje modificado' : 'viajes modificados'}`;
    const actions = document.querySelector('[data-csb-bulk-actions]');
    if (actions) actions.hidden = !bulkMode;
    document.querySelectorAll('[data-csb-mode]').forEach((button) => {
      const active = (button.dataset.csbMode === 'bulk') === bulkMode;
      button.classList.toggle('is-active', active);
      button.setAttribute('aria-pressed', active ? 'true' : 'false');
      button.disabled = revisionBusy;
    });
    document.querySelectorAll('[data-csb-bulk-save], [data-csb-bulk-cancel]').forEach((button) => { button.disabled = revisionBusy || !dirty.length; });
    rows.forEach((row) => {
      const save = row.querySelector('[data-csb-save]');
      if (save) save.hidden = bulkMode;
    });
    syncApproveVisibleButton();
  }

  function applySavedRevision(row, data) {
    ['hojaruta', 'hojaruta_fisica_codigo', 'comentario', 'correccion'].forEach((field) => {
      if (typeof data[field] === 'string' && codeInput(row, field)) codeInput(row, field).value = data[field];
    });
    ['hojaruta_fisica_revisada', 'aprobado_oficial'].forEach((field) => {
      if (typeof data[field] === 'boolean' && codeInput(row, field)) codeInput(row, field).checked = data[field];
    });
    if (data.estado) {
      row.dataset.csbDbRevision = data.estado;
      const status = row.querySelector('[data-csb-status]');
      if (status) { status.textContent = data.estado; status.className = `csb-status ${data.clase || 'csb-status--pending'}`; }
      syncStateButtons(row, data.estado);
      syncHojaRutaState(row, data.tiene_hojaruta);
      codeFields.forEach((field) => setCodeValidation(row, field, hojaRutaKey(codeInput(row, field)?.value) ? 'unique' : 'empty'));
    }
    const saved = row.querySelector('[data-csb-saved]');
    if (saved) saved.textContent = data.actualizado || '';
    if (data.importes_control) syncControlImpact(row, data.importes_control);
  }

  function lockRevisionControls() {
    const controls = Array.from(document.querySelectorAll('[data-csb-row] input, [data-csb-row] textarea, [data-csb-row] button, [data-csb-mode], [data-csb-approve-visible], [data-csb-bulk-save], [data-csb-bulk-cancel], [data-csb-manual-open]'));
    const previous = controls.map((control) => ({ control, disabled: control.disabled }));
    controls.forEach((control) => { control.disabled = true; });
    return () => previous.forEach(({ control, disabled }) => { control.disabled = disabled; });
  }

  async function saveRevisionRows(target, isBulk, button) {
    if (revisionBusy || !target.length || (!canEdit && !canApprove)) return;
    if (target.length > 300) { showNotice('El limite es 300 viajes por lote. Guarda por rangos de fechas mas cortos.', false); return; }
    for (const row of target) {
      for (const field of codeFields) {
        if (canEdit && !validateLocalCode(row, field)) {
          showNotice(field === 'hojaruta' ? 'Hay una hoja de ruta repetida entre los viajes en pantalla.' : 'Hay un codigo de hoja fisica repetido entre los viajes en pantalla.', false);
          row.hidden = false;
          codeInput(row, field)?.focus();
          return;
        }
      }
    }
    if (isBulk && !window.confirm(`Guardar cambios de ${target.length} ${target.length === 1 ? 'viaje' : 'viajes'}?`)) return;
    // Capture authorized fields before disabling controls, and block parallel edits until the reply.
    const items = target.map(rowRevisionPayload);
    revisionBusy = true;
    codeEpoch++;
    window.clearTimeout(codeTimer);
    codeQueue.clear();
    const unlock = lockRevisionControls();
    const originalHtml = button.innerHTML;
    const persistedRows = [];
    button.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>' + (isBulk ? ' Guardar cambios' : '');
    try {
      for (let i = 0; i < target.length; i++) {
        const row = target[i];
        if (items[i].estado === 'ANULADO' && row.dataset.csbDbRevision !== 'ANULADO' && row.dataset.csbHasControlAmounts === '1') {
          if (!await confirmControlAnnulment(row)) return;
          items[i].confirmar_importes_control = '1';
        }
      }
      const fd = new FormData();
      fd.append('csrf', csrf);
      fd.append('action', isBulk ? (canEdit ? 'bulk_update_revision' : 'bulk_update_approval') : (canEdit ? 'update_revision' : 'update_approval'));
      if (isBulk) fd.append('items', JSON.stringify(items));
      else Object.entries(items[0]).forEach(([field, value]) => fd.append(field, value));
      const res = await fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
      const json = await res.json();
      if (!json.ok) {
        const row = target.find((item) => String(json.data?.id) === item.dataset.csbRow) || target[0];
        if (json.data?.importes_control) syncControlImpact(row, json.data.importes_control);
        if (json.data?.duplicada) {
          const field = json.data.field || 'hojaruta';
          setCodeValidation(row, field, 'duplicate', json.data.duplicado);
          row.hidden = false;
          // Focus after controls are restored.
          window.setTimeout(() => codeInput(row, field)?.focus(), 0);
        }
        throw new Error(json.message || 'No se pudo guardar.');
      }
      const saved = isBulk ? json.data?.rows : [{ ...json.data, id: items[0].id }];
      if (!Array.isArray(saved) || saved.length !== target.length) throw new Error('Respuesta incompleta. Actualiza la pagina para comprobar el guardado.');
      saved.forEach((data) => {
        const row = target.find((item) => item.dataset.csbRow === String(data.id));
        if (row) {
          applySavedRevision(row, data);
          persistedRows.push(row);
        }
      });
      codeCache.clear();
      showNotice(isBulk ? `${target.length} viajes guardados.` : (json.message || 'Cambios guardados.'), true);
    } catch (error) {
      showNotice(error.message || 'No se pudo guardar.', false);
    } finally {
      unlock();
      revisionBusy = false;
      button.innerHTML = originalHtml;
      persistedRows.forEach((row) => {
        syncStateButtons(row, codeInput(row, 'estado')?.value || row.dataset.csbDbRevision);
        rowBaselines.set(row, rowRevisionPayload(row));
      });
      syncBulkBar();
      if (hojaRutaSortActive) applyHojaRutaSort();
    }
  }

  function saveRow(button) {
    const row = button.closest('[data-csb-row]');
    if (row) return saveRevisionRows([row], false, button);
  }

  function setupBulkRevision() {
    rows.forEach((row) => {
      rowBaselines.set(row, rowRevisionPayload(row));
      row.querySelectorAll('[data-csb-field]').forEach((input) => {
        input.addEventListener('input', syncBulkBar);
        input.addEventListener('change', syncBulkBar);
      });
    });
    document.querySelectorAll('[data-csb-mode]').forEach((button) => button.addEventListener('click', () => {
      if (revisionBusy) return;
      bulkMode = button.dataset.csbMode === 'bulk';
      syncBulkBar();
    }));
    document.querySelector('[data-csb-bulk-save]')?.addEventListener('click', (event) => saveRevisionRows(dirtyRows(), true, event.currentTarget));
    document.querySelector('[data-csb-approve-visible]')?.addEventListener('click', approveVisibleRows);
    document.querySelector('[data-csb-bulk-cancel]')?.addEventListener('click', () => {
      if (revisionBusy || !window.confirm('Descartar los cambios pendientes de todos los viajes?')) return;
      codeEpoch++;
      window.clearTimeout(codeTimer);
      codeQueue.clear();
      dirtyRows().forEach((row) => {
        const baseline = rowBaselines.get(row);
        Object.entries(baseline).forEach(([field, value]) => {
          const input = codeInput(row, field);
          if (!input) return;
          if (input.type === 'checkbox') input.checked = value === '1';
          else input.value = value;
        });
        syncStateButtons(row, baseline.estado || row.dataset.csbDbRevision);
        codeFields.forEach((field) => validateLocalCode(row, field));
      });
      codeCache.clear();
      syncBulkBar();
    });
    window.addEventListener('beforeunload', (event) => {
      if (revisionBusy || dirtyRows().length) { event.preventDefault(); event.returnValue = ''; }
    });
    syncBulkBar();
  }

  function hojaRutaSortValue(row) {
    return compact(row.querySelector('[data-csb-field="hojaruta"]')?.value || '');
  }

  function applyHojaRutaSort() {
    const tableBody = document.querySelector('[data-csb-table] tbody');
    if (!tableBody || !rows.length) return;

    const orderedRows = [...rows];

    if (hojaRutaSortActive) {
      orderedRows.sort((a, b) => {
        const valueA = hojaRutaSortValue(a);
        const valueB = hojaRutaSortValue(b);
        const emptyA = valueA === '';
        const emptyB = valueB === '';

        if (emptyA !== emptyB) return emptyA ? 1 : -1;

        if (!emptyA && !emptyB) {
          const compared = valueA.localeCompare(valueB, 'es-PE', {
            numeric: true,
            sensitivity: 'base'
          });
          if (compared !== 0) return compared;
        }

        return (originalRowOrder.get(a) ?? 0) - (originalRowOrder.get(b) ?? 0);
      });
    } else {
      orderedRows.sort((a, b) =>
        (originalRowOrder.get(a) ?? 0) - (originalRowOrder.get(b) ?? 0)
      );
    }

    orderedRows.forEach((row) => tableBody.appendChild(row));
  }

  function syncHojaRutaSortButton() {
    if (!sortHojaRutaButton) return;

    const label = sortHojaRutaButton.querySelector('[data-csb-sort-hojaruta-label]');
    const icon = sortHojaRutaButton.querySelector('i');

    sortHojaRutaButton.classList.toggle('is-active', hojaRutaSortActive);
    sortHojaRutaButton.setAttribute('aria-pressed', hojaRutaSortActive ? 'true' : 'false');
    sortHojaRutaButton.title = hojaRutaSortActive
      ? 'Restaurar el orden operativo original'
      : 'Ordenar visualmente por Hoja de Ruta';

    if (label) {
      label.textContent = hojaRutaSortActive
        ? 'Restaurar orden horario'
        : 'Ordenar por Hoja de Ruta';
    }

    if (icon) {
      icon.className = hojaRutaSortActive
        ? 'bi bi-arrow-counterclockwise'
        : 'bi bi-sort-numeric-down';
    }
  }

  function setupHojaRutaSort() {
    if (!sortHojaRutaButton) return;

    sortHojaRutaButton.addEventListener('click', () => {
      hojaRutaSortActive = !hojaRutaSortActive;
      applyHojaRutaSort();
      syncHojaRutaSortButton();

      showNotice(
        hojaRutaSortActive
          ? 'Orden visual aplicado por Hoja de Ruta. Las filas sin Hoja de Ruta quedan al final.'
          : 'Se restauró el orden operativo original.',
        true
      );
    });

    syncHojaRutaSortButton();
  }

  function setupHojaRutaList() {
    const openButton = document.querySelector('[data-csb-hojarutas-open]');
    const modalEl = document.getElementById('csbHojaRutaListModal');
    const listEl = modalEl?.querySelector('[data-csb-hojarutas-list]');
    const totalEl = modalEl?.querySelector('[data-csb-hojarutas-total]');
    const completasEl = modalEl?.querySelector('[data-csb-hojarutas-completas]');
    const pendientesEl = modalEl?.querySelector('[data-csb-hojarutas-pendientes]');
    const excelButton = modalEl?.querySelector('[data-csb-hojarutas-excel]');

    if (!openButton || !modalEl || !listEl || !window.bootstrap) return;

    const modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);

    // Se toma el DOM en el orden visual actual para respetar filtros y ordenamientos de pantalla.
    const visibleRowsNow = () => Array.from(document.querySelectorAll('[data-csb-row]'))
      .filter((row) => !row.hidden);

    const routeRowData = (row) => {
      const fecha = compact(row.dataset.csbTransferDate || '');
      const hora = compact(row.dataset.csbTransferHour || '');
      const unidad = compact(row.dataset.csbTransferUnit || '');
      const servicio = compact(row.dataset.csbTransferService || '');
      const origen = compact(row.dataset.csbTransferOrigin || '');
      const destino = compact(row.dataset.csbTransferDestination || '');
      const rutaExtra = compact(row.dataset.csbTransferRoute || '');
      const hojaRuta = compact(row.querySelector('[data-csb-field="hojaruta"]')?.value || '');
      const revision = compact(row.dataset.csbDbRevision || row.querySelector('[data-csb-field="estado"]')?.value || '');
      const duplicate = row.dataset.csbHojarutaDuplicate === '1';
      const conductores = rowDriversList(row);

      return {
        fecha,
        hora,
        unidad,
        servicio,
        origen,
        destino,
        rutaExtra,
        hojaRuta,
        conductor1: conductores[0]?.name || '',
        licencia1: conductores[0]?.license || '',
        conductor2: conductores[1]?.name || '',
        licencia2: conductores[1]?.license || '',
        revision,
        duplicate,
        estadoHojaRuta: duplicate ? 'DUPLICADA' : (hojaRuta ? 'REGISTRADA' : 'PENDIENTE')
      };
    };

    const excelSafe = (value) => {
      const text = compact(value);
      return /^[=+\-@]/.test(text) ? `'${text}` : text;
    };

    const renderList = () => {
      const visibleRows = visibleRowsNow();
      let completas = 0;

      const html = visibleRows.map((row) => {
        const data = routeRowData(row);
        if (data.hojaRuta) completas += 1;

        const routeLabel = `${data.origen || '-'} → ${data.destino || '-'}${data.rutaExtra ? ` · ${data.rutaExtra}` : ''}`;
        const statusClass = data.duplicate
          ? 'is-duplicate'
          : (data.hojaRuta ? 'is-complete' : 'is-pending');

        return `<article class="csb-route-list-item ${statusClass}">
          <div class="csb-route-list-main">
            <div class="csb-route-list-trip">
              <span>${escapeHtml([data.fecha, data.hora].filter(Boolean).join(' · ') || '-')}</span>
              <strong>${escapeHtml(data.unidad || 'Unidad sin identificar')}</strong>
              <small>${escapeHtml(routeLabel)}</small>
            </div>
            <span class="csb-route-list-status">${escapeHtml(data.estadoHojaRuta)}</span>
          </div>
          <div class="csb-route-list-code">
            <span>Hoja de Ruta</span>
            <strong>${escapeHtml(data.hojaRuta || 'Sin Hoja de Ruta registrada')}</strong>
          </div>
        </article>`;
      }).join('');

      const total = visibleRows.length;
      if (totalEl) totalEl.textContent = new Intl.NumberFormat('es-PE').format(total);
      if (completasEl) completasEl.textContent = new Intl.NumberFormat('es-PE').format(completas);
      if (pendientesEl) pendientesEl.textContent = new Intl.NumberFormat('es-PE').format(total - completas);

      listEl.innerHTML = html || '<div class="csb-route-list-empty">No hay viajes visibles con los filtros actuales.</div>';
    };

    const exportExcel = () => {
      const visibleRows = visibleRowsNow();
      if (!visibleRows.length) {
        showNotice('No hay viajes visibles para exportar.', false);
        return;
      }

      if (!window.XLSX || !window.XLSX.utils) {
        showNotice('No se pudo cargar el generador de Excel.', false);
        return;
      }

      const data = visibleRows.map(routeRowData);
      const completas = data.filter((item) => item.hojaRuta).length;
      const pendientes = data.length - completas;

      const table = data.map((item, index) => [
        index + 1,
        excelSafe(item.fecha),
        excelSafe(item.hora),
        excelSafe(item.unidad),
        excelSafe(item.servicio),
        excelSafe(item.conductor1),
        excelSafe(item.licencia1),
        excelSafe(item.conductor2),
        excelSafe(item.licencia2),
        excelSafe(item.origen),
        excelSafe(item.destino),
        excelSafe(item.rutaExtra),
        excelSafe(item.hojaRuta),
        excelSafe(item.estadoHojaRuta),
        excelSafe(item.revision)
      ]);

      const aoa = [
        ['NORTE360 - HOJAS DE RUTA'],
        ['Periodo operativo', excelSafe(report.period || '-')],
        ['Viajes visibles', data.length, 'Con Hoja de Ruta', completas, 'Pendientes', pendientes],
        [],
        ['N°', 'Fecha operativa', 'Hora', 'Unidad', 'Servicio', 'Conductor 1', 'Licencia 1', 'Conductor 2', 'Licencia 2', 'Origen', 'Destino', 'Ruta intermedia', 'Hoja de Ruta', 'Estado H.R.', 'Revisión'],
        ...table
      ];

      const ws = window.XLSX.utils.aoa_to_sheet(aoa);

      // Presentación tabular y cómoda al abrir en Excel.
      ws['!cols'] = [
        { wch: 6 },
        { wch: 16 },
        { wch: 10 },
        { wch: 24 },
        { wch: 22 },
        { wch: 32 },
        { wch: 18 },
        { wch: 32 },
        { wch: 18 },
        { wch: 22 },
        { wch: 22 },
        { wch: 34 },
        { wch: 24 },
        { wch: 16 },
        { wch: 16 }
      ];

      ws['!autofilter'] = {
        ref: `A5:O${Math.max(5, table.length + 5)}`
      };

      const wb = window.XLSX.utils.book_new();
      window.XLSX.utils.book_append_sheet(wb, ws, 'Hojas de Ruta');

      const fechaIni = String(cfg.fechaInicio || cfg.fechaOperativa || '').replace(/-/g, '');
      const fechaFin = String(cfg.fechaFin || cfg.fechaOperativa || '').replace(/-/g, '');
      const rango = fechaIni && fechaFin && fechaIni !== fechaFin
        ? `${fechaIni}_${fechaFin}`
        : (fechaIni || fechaFin || moneyDate().slice(0, 8));

      window.XLSX.writeFile(wb, `hojas_de_ruta_${rango}.xlsx`, {
        compression: true
      });

      showNotice(`Excel generado con ${data.length} viajes visibles.`, true);
    };

    openButton.addEventListener('click', () => {
      renderList();
      document.querySelector('[data-csb-notice]')?.classList.remove('is-visible');
      modal.show();
    });

    excelButton?.addEventListener('click', exportExcel);
  }

  const operationalStateLabels = {
    PENDIENTE: 'Pendientes',
    VALIDADO: 'Validados',
    OBSERVADO: 'Observados',
    CORREGIDO: 'Corregidos',
    ANULADO: 'Anulados',
    MANUAL: 'Manuales',
    TRANSBORDADO: 'Transbordados',
    TRANSBORDO: 'Transbordos'
  };

  function excelOperativeDate(value) {
    // Excel serials use 1899-12-30 for dates from March 1900 onward.
    const serial = Date.parse(`${value}T00:00:00Z`) / 86400000 + 25569;
    return serial >= 61 ? { t: 'n', v: serial, z: 'dd/mm/yyyy' } : value;
  }

  function excelDepartureTime(value) {
    const parts = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(value);
    if (!parts) return value === '-' ? '' : value;
    const minutes = Number(parts[1]) * 60 + Number(parts[2]);
    return { t: 'n', v: minutes / 1440, z: 'hh:mm' };
  }

  function appendBusExcelSheet(utils, workbook, name, columns, records) {
    const sheet = utils.aoa_to_sheet([
      ['Periodo operativo', report.period || ''],
      [],
      columns.map(([label]) => label),
      ...records
    ]);
    sheet['!cols'] = columns.map(([, width]) => ({ wch: width }));
    sheet['!autofilter'] = {
      ref: utils.encode_range({ s: { r: 2, c: 0 }, e: { r: records.length + 2, c: columns.length - 1 } })
    };
    utils.book_append_sheet(workbook, sheet, name);
  }

  function excelTextParts(text) {
    const cellLimit = 32767;
    const parts = [];
    while (text.length > cellLimit) {
      // Keep surrogate pairs together across continuation cells.
      const end = /[\uD800-\uDBFF]/.test(text[cellLimit - 1]) ? cellLimit - 1 : cellLimit;
      parts.push(text.slice(0, end));
      text = text.slice(end);
    }
    parts.push(text);
    return parts;
  }

  function exportBusExcel() {
    const visible = currentVisibleRows();
    if (!visible.length) {
      showNotice('No hay viajes visibles para exportar.', false);
      return;
    }

    const xlsx = window.XLSX;
    if (!xlsx?.utils || typeof xlsx.writeFile !== 'function') {
      showNotice('No se pudo cargar el generador de Excel.', false);
      return;
    }

    try {
      const buses = new Map();
      const stateKeys = Object.keys(operationalStateLabels);
      const commentFields = [['comentario', 'Comentario de revisión'], ['correccion', 'Corrección']];
      const detailColumns = [
        ['Fecha operativa', 18], ['Hora', 10], ['N.° bus', 12], ['Placa', 14], ['Servicio', 19],
        ['Origen', 22], ['Destino', 22], ['Ruta', 36], ['Número MTC', 18], ['Estado', 18],
        ...commentFields.map(([, label]) => [label, 46])
      ];
      const continuationColumns = new Map();
      const detail = visible.map((row) => {
        const data = row.dataset;
        const bus = compact(data.csbReportBus);
        const plate = compact(data.csbReportPlaca);
        const unit = Number(data.csbTransferIdplaca) > 0 ? `id:${data.csbTransferIdplaca}`
          : (plate ? `placa:${plate.toUpperCase()}` : `bus:${bus.toUpperCase()}`);
        const savedState = rowRevisionText(row);
        const state = stateKeys.includes(savedState) ? savedState : 'PENDIENTE';

        if (!buses.has(unit)) {
          buses.set(unit, { numbers: new Set(), plates: new Set(), states: new Map(), total: 0 });
        }
        const summary = buses.get(unit);
        if (bus) summary.numbers.add(bus);
        if (plate) summary.plates.add(plate);
        summary.total += 1;
        summary.states.set(state, (summary.states.get(state) || 0) + 1);

        const saved = rowBaselines.get(row);
        const comments = commentFields.map(([field]) => excelTextParts(saved?.[field] ?? codeInput(row, field)?.value ?? ''));
        const record = [
          excelOperativeDate(compact(data.csbTransferDate)),
          excelDepartureTime(compact(data.csbTransferHour)),
          bus,
          plate,
          compact(data.csbTransferService),
          compact(data.csbTransferOrigin),
          compact(data.csbTransferDestination),
          compact(data.csbTransferRoute),
          compact(saved?.hojaruta ?? codeInput(row, 'hojaruta')?.value),
          state,
          ...comments.map(([first]) => first)
        ];
        comments.forEach((parts, fieldIndex) => {
          parts.slice(1).forEach((part, index) => {
            const label = `${commentFields[fieldIndex][1]} (continuación ${index + 1})`;
            if (!continuationColumns.has(label)) {
              continuationColumns.set(label, detailColumns.length + continuationColumns.size);
            }
            record[continuationColumns.get(label)] = part;
          });
        });
        return record;
      });

      const summary = Array.from(buses.values(), ({ numbers, plates, states, total }) => [
        Array.from(numbers).join(' / '),
        Array.from(plates).join(' / '),
        total,
        total - (states.get('ANULADO') || 0),
        ...stateKeys.map((state) => states.get(state) || 0)
      ]);
      const workbook = xlsx.utils.book_new();
      appendBusExcelSheet(xlsx.utils, workbook, 'Resumen por bus', [
        ['N.° bus', 16], ['Placa', 16], ['Total de registros', 20], ['Viajes sin anulación', 23],
        ...Object.values(operationalStateLabels).map((label) => [label, label.length + 5])
      ], summary);
      appendBusExcelSheet(xlsx.utils, workbook, 'Detalle de viajes', [
        ...detailColumns,
        ...Array.from(continuationColumns.keys(), (label) => [label, 46])
      ], detail);

      xlsx.writeFile(workbook, `${report.fileBase || 'consolidado_salidas_buses'}.xlsx`, { compression: true });
      const count = visible.length.toLocaleString('es-PE');
      showNotice(`Excel generado con ${count} ${visible.length === 1 ? 'registro visible' : 'registros visibles'}.`, true);
    } catch (error) {
      console.error('Error al exportar Excel de buses', error);
      showNotice('No se pudo generar el Excel de buses.', false);
    }
  }

  function setupOperationalSummary() {
    const openButton = document.querySelector('[data-csb-general-open]');
    const modalEl = document.getElementById('csbGeneralSummaryModal');
    const bodyEl = modalEl?.querySelector('[data-csb-general-body]');
    const totalEl = modalEl?.querySelector('[data-csb-general-total]');
    const datesEl = modalEl?.querySelector('[data-csb-general-dates]');
    const statusesEl = modalEl?.querySelector('[data-csb-general-statuses]');
    const excelButton = modalEl?.querySelector('[data-csb-general-excel]');
    const filterForm = document.querySelector('.csb-filter form');

    if (!openButton || !modalEl || !bodyEl || !window.bootstrap) return;

    const modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
    const stateKeys = Object.keys(operationalStateLabels);

    const visibleRowsNow = () => Array.from(document.querySelectorAll('[data-csb-row]'))
      .filter((row) => !row.hidden);

    const normalizeState = (row) => {
      const state = rowRevisionText(row);
      return stateKeys.includes(state) ? state : 'PENDIENTE';
    };

    const formatDate = (isoDate) => {
      const match = String(isoDate || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
      return match ? `${match[3]}/${match[2]}/${match[1]}` : compact(isoDate || '-');
    };

    const buildSummary = () => {
      const summaryMap = new Map();

      visibleRowsNow().forEach((row) => {
        const fecha = compact(row.dataset.csbTransferDate || '');
        if (!fecha) return;

        if (!summaryMap.has(fecha)) {
          const counters = { TOTAL: 0 };
          stateKeys.forEach((key) => { counters[key] = 0; });
          summaryMap.set(fecha, counters);
        }

        const counters = summaryMap.get(fecha);
        const estado = normalizeState(row);
        counters.TOTAL += 1;
        counters[estado] += 1;
      });

      return Array.from(summaryMap.entries())
        .sort(([dateA], [dateB]) => dateA.localeCompare(dateB))
        .map(([fecha, counts]) => ({ fecha, ...counts }));
    };

    const statusCell = (value, state) => {
      const n = Number(value || 0);
      return `<span class="csb-general-count ${n ? `is-${state.toLowerCase()}` : 'is-zero'}">${new Intl.NumberFormat('es-PE').format(n)}</span>`;
    };

    const renderSummary = () => {
      const summary = buildSummary();
      const visibleRows = visibleRowsNow();
      const presentStates = new Set();

      visibleRows.forEach((row) => presentStates.add(normalizeState(row)));

      if (totalEl) totalEl.textContent = new Intl.NumberFormat('es-PE').format(visibleRows.length);
      if (datesEl) datesEl.textContent = new Intl.NumberFormat('es-PE').format(summary.length);
      if (statusesEl) statusesEl.textContent = new Intl.NumberFormat('es-PE').format(presentStates.size);

      if (!summary.length) {
        bodyEl.innerHTML = '<tr><td colspan="10" class="csb-general-empty">No hay viajes visibles con los filtros actuales.</td></tr>';
        return;
      }

      bodyEl.innerHTML = summary.map((item) => `
        <tr>
          <td>
            <div class="csb-general-date-cell">
              <div class="csb-general-date">
                <i class="bi bi-calendar2-check"></i>
                <strong>${escapeHtml(formatDate(item.fecha))}</strong>
              </div>
              <button
                type="button"
                class="csb-general-filter-btn"
                data-csb-general-filter-date="${escapeHtml(item.fecha)}"
                title="Filtrar la vista únicamente por ${escapeHtml(formatDate(item.fecha))}"
              >
                <i class="bi bi-funnel"></i>
                Ver fecha
              </button>
            </div>
          </td>
          <td><strong class="csb-general-total">${new Intl.NumberFormat('es-PE').format(item.TOTAL)}</strong></td>
          <td>${statusCell(item.PENDIENTE, 'PENDIENTE')}</td>
          <td>${statusCell(item.VALIDADO, 'VALIDADO')}</td>
          <td>${statusCell(item.OBSERVADO, 'OBSERVADO')}</td>
          <td>${statusCell(item.CORREGIDO, 'CORREGIDO')}</td>
          <td>${statusCell(item.ANULADO, 'ANULADO')}</td>
          <td>${statusCell(item.MANUAL, 'MANUAL')}</td>
          <td>${statusCell(item.TRANSBORDADO, 'TRANSBORDADO')}</td>
          <td>${statusCell(item.TRANSBORDO, 'TRANSBORDO')}</td>
        </tr>
      `).join('');
    };

    const applyDateFilter = (date) => {
      if (!filterForm) {
        showNotice('No se encontró el formulario de filtros.', false);
        return;
      }

      const startInput = filterForm.querySelector('[name="fecha_inicio"]');
      const endInput = filterForm.querySelector('[name="fecha_fin"]');
      if (!startInput || !endInput) {
        showNotice('No se encontraron los filtros de fecha operativa.', false);
        return;
      }

      startInput.value = date;
      endInput.value = date;
      modal.hide();

      if (typeof filterForm.requestSubmit === 'function') {
        filterForm.requestSubmit();
      } else {
        filterForm.submit();
      }
    };

    const excelSafe = (value) => {
      const text = compact(value);
      return /^[=+\-@]/.test(text) ? `'${text}` : text;
    };

    const exportExcel = () => {
      const summary = buildSummary();
      if (!summary.length) {
        showNotice('No hay datos visibles para exportar.', false);
        return;
      }

      if (!window.XLSX || !window.XLSX.utils) {
        showNotice('No se pudo cargar el generador de Excel.', false);
        return;
      }

      const aoa = [
        ['NORTE360 - RESUMEN DE ESTADOS POR FECHA OPERATIVA'],
        ['Periodo visible', excelSafe(report.period || '-')],
        ['Viajes visibles', summary.reduce((total, item) => total + Number(item.TOTAL || 0), 0), 'Fechas operativas', summary.length],
        [],
        ['Fecha operativa', 'Total', 'Pendiente', 'Validado', 'Observado', 'Corregido', 'Anulado', 'Manual', 'Transbordado', 'Transbordo'],
        ...summary.map((item) => [
          excelSafe(formatDate(item.fecha)),
          item.TOTAL,
          item.PENDIENTE,
          item.VALIDADO,
          item.OBSERVADO,
          item.CORREGIDO,
          item.ANULADO,
          item.MANUAL,
          item.TRANSBORDADO,
          item.TRANSBORDO
        ])
      ];

      const ws = window.XLSX.utils.aoa_to_sheet(aoa);
      ws['!cols'] = [
        { wch: 18 },
        { wch: 10 },
        { wch: 12 },
        { wch: 12 },
        { wch: 12 },
        { wch: 12 },
        { wch: 12 },
        { wch: 12 },
        { wch: 15 },
        { wch: 13 }
      ];
      ws['!autofilter'] = {
        ref: `A5:J${Math.max(5, summary.length + 5)}`
      };

      const wb = window.XLSX.utils.book_new();
      window.XLSX.utils.book_append_sheet(wb, ws, 'Resumen por fecha');

      const fechaIni = String(cfg.fechaInicio || cfg.fechaOperativa || '').replace(/-/g, '');
      const fechaFin = String(cfg.fechaFin || cfg.fechaOperativa || '').replace(/-/g, '');
      const rango = fechaIni && fechaFin && fechaIni !== fechaFin
        ? `${fechaIni}_${fechaFin}`
        : (fechaIni || fechaFin || moneyDate().slice(0, 8));

      window.XLSX.writeFile(wb, `resumen_estados_viajes_${rango}.xlsx`, {
        compression: true
      });

      showNotice(`Excel generado con ${summary.length} fechas operativas.`, true);
    };

    openButton.addEventListener('click', () => {
      renderSummary();
      document.querySelector('[data-csb-notice]')?.classList.remove('is-visible');
      modal.show();
    });

    bodyEl.addEventListener('click', (event) => {
      const button = event.target.closest('[data-csb-general-filter-date]');
      if (!button) return;
      const date = compact(button.dataset.csbGeneralFilterDate || '');
      if (date) applyDateFilter(date);
    });

    excelButton?.addEventListener('click', exportExcel);
  }

  function setupRevisionFilter() {
    const filter = document.querySelector('[data-csb-revision-filter]');
    if (!filter) return;
    const menu = filter.querySelector('details');
    const toggle = menu.querySelector('summary');
    const value = toggle.querySelector('[data-csb-revision-filter-value]');

    filter.addEventListener('change', () => {
      const checked = filter.querySelectorAll('input:checked');
      value.textContent = checked.length > 1 ? `${checked.length} seleccionados` : (checked[0]?.value || 'Todos');
    });
    document.addEventListener('click', (event) => {
      if (menu.open && !filter.contains(event.target)) menu.open = false;
    });
    menu.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' || !menu.open) return;
      menu.open = false;
      toggle.focus();
    });
  }

  function setupScreenFilters() {
    const groupWrap = document.querySelector('[data-csb-group-filter]');
    const amountWrap = document.querySelector('[data-csb-amount-filter]');

    groupWrap?.querySelectorAll('[data-csb-group]').forEach((button) => {
      button.addEventListener('click', () => {
        groupWrap.querySelectorAll('[data-csb-group]').forEach((btn) => {
          const selected = btn === button;
          btn.classList.toggle('is-active', selected);
          btn.setAttribute('aria-pressed', selected ? 'true' : 'false');
        });
        applyScreenFilters();
      });
    });

    amountWrap?.querySelectorAll('[data-csb-amount]').forEach((button) => {
      button.addEventListener('click', () => {
        if (button.disabled) return;
        amountWrap.querySelectorAll('[data-csb-amount]').forEach((btn) => {
          const selected = btn === button;
          btn.classList.toggle('is-active', selected);
          btn.setAttribute('aria-pressed', selected ? 'true' : 'false');
        });
        applyScreenFilters();
      });
    });

    applyScreenFilters();
  }

  function syncStateButtons(row, estado) {
    const value = String(estado || 'PENDIENTE').toUpperCase();
    const dbValue = String(row.dataset.csbDbRevision || value).toUpperCase();
    const hidden = row.querySelector('[data-csb-field="estado"]');
    if (hidden) {
      hidden.value = value;
    }
    row.querySelectorAll('[data-csb-state-option]').forEach((button) => {
      button.classList.toggle('is-active', String(button.dataset.csbStateOption || '').toUpperCase() === value);
    });
    const driversEditable = canEditDrivers(row);
    row.querySelectorAll('[data-csb-driver-edit]').forEach((button) => {
      button.hidden = !driversEditable;
      button.disabled = revisionBusy || !driversEditable;
    });
    row.querySelectorAll('[data-csb-driver-add]').forEach((button) => {
      const driverCount = row.querySelectorAll('[data-csb-driver-line]').length;
      const canAdd = driversEditable && driverCount < 2;
      button.hidden = !canAdd;
      button.disabled = revisionBusy || !canAdd;
    });
    const swap = row.querySelector('[data-csb-driver-swap]');
    if (swap) {
      const allowed = canEdit && cfg.canSwapDrivers === true && row.querySelectorAll('[data-csb-driver-line]').length === 2;
      swap.hidden = !allowed;
      swap.disabled = revisionBusy || !allowed;
    }
    row.classList.toggle(
      'csb-row--cancel-selected',
      value === 'ANULADO' && row.dataset.csbHasControlAmounts === '1' && dbValue !== 'ANULADO'
    );
  }


  function syncHojaRutaState(row, hasHojaRuta) {
    const active = Boolean(hasHojaRuta);
    row.dataset.csbHasHojaruta = active ? '1' : '0';
    row.classList.toggle('csb-row--hojaruta', active);

    if (row.dataset.csbHojarutaDuplicate === '1') {
      return;
    }
    setHojaRutaValidation(row, active ? 'unique' : 'empty');
  }

  function cellText(td) {
    const drivers = td.querySelector('.csb-drivers');
    if (drivers) {
      const lines = Array.from(drivers.querySelectorAll('[data-csb-driver-text]'))
        .map((span) => compact(span.textContent))
        .filter(Boolean);
      return lines.length ? lines.join('\n') : compact(drivers.textContent);
    }
    const textareas = td.querySelectorAll('textarea');
    if (textareas.length) {
      return Array.from(textareas).map((area) => compact(area.value)).filter(Boolean).join('\n');
    }
    if (td.querySelector('[data-csb-approval-control], [data-csb-pending]')) {
      const textCell = td.cloneNode(true);
      textCell.querySelectorAll('[data-csb-approval-control], [data-csb-pending]').forEach((control) => control.remove());
      return compact(textCell.textContent);
    }
    return compact(td.textContent);
  }

  function tablePayload() {
    const table = document.querySelector('[data-csb-table]');
    if (!table) return { head: [], body: [] };

    const ths = Array.from(table.querySelectorAll('thead th'));
    const head = ths.filter((th) => !th.hasAttribute('data-csb-report-exclude'))
      .map((th) => compact(th.textContent));
    const body = rows
      .filter((row) => !row.hidden)
      .map((row) => Array.from(row.children)
        .filter((td) => !td.hasAttribute('data-csb-report-exclude')).map((td) => {
        if (td.querySelector('[data-csb-field="hojaruta"]')) {
          const reviewed = physicalRouteReviewed(td);
          return physicalRoutePdfCell(cellText(td) || '-', reviewed === true ? true : null);
        }
        return cellText(td);
      }));
    return { head, body };
  }

  function drawReportInfo(doc, left, top, width) {
    doc.setFillColor(245, 248, 251);
    doc.setDrawColor(214, 226, 239);
    doc.roundedRect(left, top, width, 18, 2, 2, 'FD');
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(8.2);
    doc.setTextColor(18, 42, 64);
    doc.text('Resumen del consolidado', left + 4, top + 5.8);

    doc.setFont('helvetica', 'normal');
    doc.setFontSize(7.2);
    doc.setTextColor(71, 85, 105);
    const filters = [
      `Periodo operativo: ${report.period || '-'}`,
      `Revision: ${report.revision || 'TODOS'}`,
      report.buscar ? `Busqueda: ${report.buscar}` : ''
    ].filter(Boolean).join(' | ');
    doc.text(doc.splitTextToSize(filters, width - 8), left + 4, top + 11);
  }

  async function exportPdf() {
    const payload = tablePayload();
    if (!payload.body.length) {
      showNotice('No hay registros visibles para exportar.', false);
      return;
    }
    if (!window.N360PDF || !window.jspdf || !window.jspdf.jsPDF) {
      showNotice('No se pudo cargar el generador PDF.', false);
      return;
    }

    try {
      const doc = await window.N360PDF.createDocument({
        orientation: 'landscape',
        title: report.title || 'CONSOLIDADO DE SALIDAS DE BUSES',
        secondTitle: report.subtitle || 'Buses con programacion cerrada',
        description: 'Consolidado generado desde la tabla auxiliar del cierre operativo diario.',
        docCode: report.docCode || 'FLOTA_CONS_SALIDAS',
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

          if (typeof doc.autoTable !== 'function') {
            throw new Error('No se pudo cargar jsPDF AutoTable.');
          }

          drawReportInfo(doc, left, y, width);
          doc.autoTable({
            head: [payload.head],
            body: payload.body,
            startY: y + 25,
            margin: { left, right, top: 32, bottom: 22 },
            rowPageBreak: 'avoid',
            styles: {
              fontSize: 6.4,
              cellPadding: 1.25,
              overflow: 'linebreak',
              valign: 'middle',
              lineColor: [226, 232, 240],
              lineWidth: 0.08
            },
            headStyles: {
              fillColor: [20, 38, 61],
              textColor: 255,
              fontStyle: 'bold',
              halign: 'center'
            },
            alternateRowStyles: { fillColor: [249, 251, 253] },
            columnStyles: {
              0: { cellWidth: 24, halign: 'center' },
              1: { cellWidth: 15, halign: 'center' },
              2: { cellWidth: 28 },
              3: { cellWidth: 44 },
              4: { cellWidth: 34 },
              5: { cellWidth: 48 },
              6: { cellWidth: 24, halign: 'center' },
              7: { cellWidth: 44 }
            },
            didParseCell: function (data) {
              if (data.section !== 'body') return;
              if (data.column.index === 6) {
                data.cell.styles.fontStyle = 'bold';
                const raw = String(data.cell.raw || '').toUpperCase();
                if (raw.includes('VALIDADO')) data.cell.styles.textColor = [5, 112, 68];
                if (raw.includes('OBSERVADO')) data.cell.styles.textColor = [170, 36, 31];
                if (raw.includes('CORREGIDO')) data.cell.styles.textColor = [7, 89, 133];
              }
            },
            didDrawCell: function (data) {
              drawPhysicalRoutePdfCell(doc, data);
            }
          });
        }
      });

      doc.save(`${report.fileBase || 'consolidado_salidas_buses'}_${moneyDate()}.pdf`);
    } catch (error) {
      console.error(error);
      showNotice('No se pudo generar el PDF.', false);
    }
  }

  function routeReportGroups(data) {
    const map = new Map();
    data.forEach((item) => {
      const group = compact(item.group || 'SIN GRUPO') || 'SIN GRUPO';
      if (!map.has(group)) map.set(group, []);
      map.get(group).push(item);
    });
    return Array.from(map.entries()).map(([group, items]) => ({ group, items }));
  }

  function routeReportDay(value) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value || ''));
    if (!match) return '-';
    const [year, month, day] = match.slice(1).map(Number);
    const date = new Date(0);
    date.setUTCFullYear(year, month - 1, day);
    if (date.getUTCFullYear() !== year || date.getUTCMonth() !== month - 1 || date.getUTCDate() !== day) return '-';
    return ['DOMINGO', 'LUNES', 'MARTES', 'MIÉRCOLES', 'JUEVES', 'VIERNES', 'SÁBADO'][date.getUTCDay()];
  }

  const routeTransferMarks = { TRANSBORDO: '(T)', TRANSBORDADO: '(TD)' };

  function routeReportItem(index, estado) {
    const number = String(index + 1).padStart(2, '0');
    const mark = routeTransferMarks[estado];
    if (!mark && estado !== 'OBSERVADO') return number;
    // El asterisco se dibuja por separado para mantener el número en negro.
    return { content: mark ? `${number} ${mark}` : number, routeState: estado };
  }

  function drawRouteObservedStar(doc, x, y) {
    doc.saveGraphicsState();
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(10);
    doc.setTextColor(220, 0, 0);
    doc.text('*', x, y, { align: 'center' });
    doc.restoreGraphicsState();
  }

  function drawRouteLegend(doc, pageW, pageH) {
    const legend = `${routeTransferMarks.TRANSBORDO} Transbordo — Recibió pasajeros y continuó el viaje.    `
      + `${routeTransferMarks.TRANSBORDADO} Transbordado — Sus pasajeros pasaron a otro bus.`;
    doc.setFont('helvetica', 'normal');
    doc.setFontSize(7);
    doc.setTextColor(0, 0, 0);
    // Entre el margen inferior de la tabla (22 mm) y la línea del pie (15 mm).
    doc.text(legend, pageW / 2, pageH - 17.6, { align: 'center' });
  }

  function routeReportBody(items) {
    return items.map((item, index) => [
      routeReportItem(index, item.estado),
      formatIsoDate(item.fecha),
      routeReportDay(item.fecha),
      item.placa || '-',
      item.bus || '-',
      item.hora || '-',
      item.origen || '-',
      item.destino || '-',
      item.hojaRuta || ''
    ]);
  }

  function drawRouteGroupHeader(doc, left, y, width, group, total) {
    doc.setFillColor(20, 38, 61);
    doc.setDrawColor(20, 38, 61);
    doc.rect(left, y, width, 8, 'FD');
    doc.setTextColor(255, 255, 255);
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(7.4);
    doc.text(String(group || 'SIN GRUPO').toUpperCase(), left + 3, y + 5.4);
    doc.text(`${Number(total || 0).toLocaleString('es-PE')} viajes`, left + width - 3, y + 5.4, { align: 'right' });
    return y + 8;
  }

  function routeReportFilename(items) {
    const dates = items.map(item => item.fecha).filter(value => /^\d{4}-\d{2}-\d{2}$/.test(value)).sort();
    const selectedStart = cfg.fechaInicio || cfg.fechaOperativa || '';
    const from = selectedStart || dates[0] || '';
    const to = cfg.fechaFin || selectedStart || dates[dates.length - 1] || from;
    const start = from ? formatIsoDate(from).replace(/\//g, '.') : 'SIN_FECHA';
    const end = to ? formatIsoDate(to).replace(/\//g, '.') : start;
    return `HOJA DE RUTA_${start}${start === end ? '' : '_AL_' + end}_CDN.pdf`;
  }

  let routePdfBusy = false;
  async function exportRoutePdf() {
    if (routePdfBusy) return;
    const visible = currentVisibleRows().map(rowRouteReportData);
    if (!visible.length) {
      showNotice('No hay registros visibles para exportar.', false);
      return;
    }
    if (!window.N360PDF || !window.jspdf || !window.jspdf.jsPDF) {
      showNotice('No se pudo cargar el generador PDF.', false);
      return;
    }

    const buttons = Array.from(document.querySelectorAll('[data-csb-export-route-pdf]'))
      .map(button => ({button, html: button.innerHTML, disabled: button.disabled, busy: button.getAttribute('aria-busy')}));
    routePdfBusy = true;
    buttons.forEach(({button}) => { button.disabled = true; button.setAttribute('aria-busy', 'true'); });
    try {
      // El estado guardado conserva prioridad frente a una edición pendiente de la fila.
      let data = visible.filter(item => item.estado !== 'ANULADO');
      const observed = data.filter(item => item.estado === 'OBSERVADO').length;
      if (observed) {
        const message = `Hay ${observed} ${observed === 1 ? 'viaje OBSERVADO' : 'viajes OBSERVADOS'}. ¿Quieres generar el PDF incluyéndolos?`;
        const includeObserved = window.N360Dialog?.confirm
          ? await window.N360Dialog.confirm(message, {variant: 'warning', title: 'Viajes observados',
            confirmText: 'Sí, incluir observados', cancelText: 'No, excluir observados'})
          : window.confirm(message + '\nAceptar: incluir observados. Cancelar: excluir observados.');
        if (!includeObserved) data = data.filter(item => item.estado !== 'OBSERVADO');
      }
      if (!data.length) {
        showNotice('No hay viajes para exportar con esta selección. Los ANULADOS se excluyen de este PDF.', false);
        return;
      }
      buttons.forEach(({button}) => { button.innerHTML = '<i class="bi bi-file-earmark-richtext"></i> Generando PDF...'; });
      const groups = routeReportGroups(data);

      const doc = await window.N360PDF.createDocument({
        orientation: 'portrait',
        title: 'REPORTE VIAJES',
        secondTitle: report.period || 'Consolidado operativo',
        description: '',
        docCode: 'FLOTA_HOJA_RUTA_CONS',
        userName: report.generatedBy || '',
        dni: report.dni || '',
        logoLeft: report.logoLeft,
        logoRight: report.logoRight,
        useCover: false,
        content: function (doc) {
          if (typeof doc.autoTable !== 'function') {
            throw new Error('No se pudo cargar jsPDF AutoTable.');
          }

          const left = 12.7;
          const right = 12.7;
          const pageW = doc.internal.pageSize.getWidth();
          const pageH = doc.internal.pageSize.getHeight();
          const width = pageW - left - right;
          const bottomLimit = pageH - 24;
          // RUC y fecha del reporte encima de la tabla.
          doc.setTextColor(0, 0, 0);
          doc.setFont('helvetica', 'normal');
          doc.setFontSize(8);
          doc.text('RUC: 20403002101', pageW / 2, 29.5, {align: 'center'});
          doc.setFontSize(8.5);
          doc.text(report.period || formatIsoDate(data[0].fecha), pageW / 2, 33, {align: 'center'});
          let y = 36.5;
          const transferPages = new Set();

          groups.forEach((groupBlock) => {
            if (y + 38 > bottomLimit) {
              doc.addPage();
              y = 34;
            }

            y = drawRouteGroupHeader(doc, left, y, width, groupBlock.group, groupBlock.items.length);

            doc.autoTable({
              head: [['ÍTEM', 'FECHA', 'DÍA', 'PLACA', 'N.° BUS', 'HORA', 'ORIGEN', 'DESTINO', 'HOJA DE RUTA']],
              body: routeReportBody(groupBlock.items),
              startY: y,
              margin: { left, right, top: 32, bottom: 22 },
              tableWidth: width,
              rowPageBreak: 'avoid',
              styles: {
                fontSize: 7.1,
                textColor: [0, 0, 0],
                cellPadding: {top: .9, right: 1, bottom: .9, left: 1},
                minCellHeight: 4.8,
                overflow: 'linebreak',
                valign: 'middle',
                lineColor: [226, 232, 240],
                lineWidth: 0.08
              },
              headStyles: {
                fillColor: [235, 243, 250],
                textColor: [0, 0, 0],
                fontStyle: 'bold',
                halign: 'center'
              },
              alternateRowStyles: { fillColor: [249, 251, 253] },
              columnStyles: {
                0: { cellWidth: 14, halign: 'center' },
                1: { cellWidth: 18, halign: 'center' },
                2: { cellWidth: 20, halign: 'center' },
                3: { cellWidth: 19, halign: 'center' },
                4: { cellWidth: 13, halign: 'center' },
                5: { cellWidth: 13, halign: 'center' },
                6: { cellWidth: 29 },
                7: { cellWidth: 29 },
                8: { cellWidth: width - 155, halign: 'center', fontStyle: 'bold' }
              },
              didParseCell: function (cell) {
                if (cell.section === 'body' && cell.column.index === 4 && groupBlock.items[cell.row.index]?.eddie) {
                  cell.cell.styles.fillColor = [255, 255, 0];
                  cell.cell.styles.textColor = [0, 0, 0];
                }
              },
              didDrawCell: function ({ section, column, cell }) {
                if (section !== 'body' || column.index !== 0 || !cell.raw?.routeState) return;
                const state = cell.raw.routeState;
                if (state === 'OBSERVADO') {
                  const end = cell.x + (cell.width + doc.getTextWidth(cell.text[0])) / 2;
                  drawRouteObservedStar(doc, end + 1.3, cell.y + cell.height / 2 + 1);
                } else if (routeTransferMarks[state]) {
                  transferPages.add(doc.getCurrentPageInfo().pageNumber);
                }
              }
            });

            y = (doc.lastAutoTable && doc.lastAutoTable.finalY ? doc.lastAutoTable.finalY : y) + 7;
          });

          // Varios grupos pueden compartir página. Solo se explica el transbordo una vez.
          transferPages.forEach((page) => {
            doc.setPage(page);
            drawRouteLegend(doc, pageW, pageH);
          });
        }
      });

      doc.save(routeReportFilename(data));
      showNotice(`PDF Hoja de Ruta generado con ${data.length.toLocaleString('es-PE')} viajes visibles.`, true);
    } catch (error) {
      console.error(error);
      showNotice('No se pudo generar el PDF de Hoja de Ruta.', false);
    } finally {
      routePdfBusy = false;
      buttons.forEach(({button, html, disabled, busy}) => {
        button.disabled = disabled; button.innerHTML = html;
        if (busy === null) button.removeAttribute('aria-busy'); else button.setAttribute('aria-busy', busy);
      });
    }
  }

  function driverDisplay(driver) {
    const dni = compact(driver.dni || '');
    const licencia = compact(driver.licencia || '');
    const inactive = driver.es_activo === false || String(driver.estado_contrato || '').toUpperCase() !== 'ACTIVO';
    return {
      title: compact(driver.label || driver.conductor || ''),
      inactive,
      meta: [
        dni ? `DNI ${dni}` : '',
        licencia ? `Lic. ${licencia}` : '',
        inactive ? `INACTIVO${driver.estado_contrato && String(driver.estado_contrato).toUpperCase() !== 'INACTIVO' ? ` · ${String(driver.estado_contrato).toUpperCase()}` : ''}` : ''
      ].filter(Boolean).join(' · ')
    };
  }

  function normalizeDriverHistoryPayload(value) {
    let data = value;
    if (typeof value === 'string') {
      try {
        data = JSON.parse(value || '{}');
      } catch (error) {
        data = {};
      }
    }

    if (Array.isArray(data)) {
      return {
        captura_original: data,
        historial_ediciones: []
      };
    }

    if (!data || typeof data !== 'object') {
      return {
        captura_original: [],
        historial_ediciones: []
      };
    }

    return {
      captura_original: Array.isArray(data.captura_original) ? data.captura_original : [],
      historial_ediciones: Array.isArray(data.historial_ediciones) ? data.historial_ediciones : []
    };
  }

  function driverHistoryPayload(row) {
    return normalizeDriverHistoryPayload(row?.dataset?.csbDriverHistory || '{}');
  }

  function driverHistoryCountFromPayload(payload) {
    return normalizeDriverHistoryPayload(payload).historial_ediciones.length;
  }

  function setDriverHistoryPayload(row, payload) {
    if (!row) return;
    const normalized = normalizeDriverHistoryPayload(payload);
    row.dataset.csbDriverHistory = JSON.stringify(normalized);
    syncDriverHistoryButton(row, normalized);
  }

  function syncDriverHistoryButton(row, payload) {
    if (!row) return;
    const button = row.querySelector('[data-csb-driver-history-open]');
    const countEl = row.querySelector('[data-csb-driver-history-count]');
    const count = driverHistoryCountFromPayload(payload || driverHistoryPayload(row));
    if (countEl) countEl.textContent = new Intl.NumberFormat('es-PE').format(count);
    if (button) {
      button.disabled = count <= 0;
      button.title = count > 0
        ? 'Ver historial de cambios de conductor'
        : 'Sin cambios de conductor registrados';
    }
  }

  function formatHistoryDate(value) {
    const text = compact(value || '');
    const match = text.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::\d{2})?)?/);
    if (!match) return text || '-';
    const time = match[4] ? ` ${match[4]}:${match[5]}` : '';
    return `${match[3]}/${match[2]}/${match[1]}${time}`;
  }

  function driverHistoryAction(value) {
    const action = compact(value || '').toLowerCase();
    if (action === 'intercambiar_orden_conductores') return 'Intercambio conductores y pagos';
    if (action.includes('agregar')) return 'Agrego conductor';
    if (action.includes('edicion') || action.includes('editar')) return 'Edito conductor';
    return action ? action.replace(/_/g, ' ') : 'Cambio de conductor';
  }

  function originalDriverLabel(item, index) {
    if (typeof item === 'string') return compact(item) || `Conductor ${index + 1}`;
    if (!item || typeof item !== 'object') return `Conductor ${index + 1}`;
    const title = compact(item.label || item.conductor || item.nombre || item.nombres || item.texto || '');
    const meta = [
      compact(item.dni || item.DNI || ''),
      compact(item.licencia || item.nlicencia || item.clm_tra_nlicenciaconducir || '')
    ].filter(Boolean).join(' · ');
    if (title && meta) return `${title} (${meta})`;
    if (title) return title;
    return compact(JSON.stringify(item)) || `Conductor ${index + 1}`;
  }

  function renderOriginalDrivers(payload) {
    const original = normalizeDriverHistoryPayload(payload).captura_original;
    if (!original.length) return 'Sin captura original disponible.';
    return original.map((item, index) => `<span>${escapeHtml(originalDriverLabel(item, index))}</span>`).join('');
  }

  function setupDriverHistoryModal() {
    const modalEl = document.getElementById('csbDriverHistoryModal');
    if (!modalEl || !window.bootstrap) return;

    const modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
    const tripEl = modalEl.querySelector('[data-csb-driver-history-trip]');
    const unitEl = modalEl.querySelector('[data-csb-driver-history-unit]');
    const routeEl = modalEl.querySelector('[data-csb-driver-history-route]');
    const originalEl = modalEl.querySelector('[data-csb-driver-history-original]');
    const listEl = modalEl.querySelector('[data-csb-driver-history-list]');

    const renderHistory = (row) => {
      const payload = driverHistoryPayload(row);
      const entries = payload.historial_ediciones;
      const fecha = formatIsoDate(row.dataset.csbTransferDate || '');
      const hora = compact(row.dataset.csbTransferHour || '');
      const origin = compact(row.dataset.csbTransferOrigin || '');
      const destination = compact(row.dataset.csbTransferDestination || '');
      const extra = compact(row.dataset.csbTransferRoute || '');

      if (tripEl) tripEl.textContent = `#${row.dataset.csbRow || '-'} · ${[fecha, hora].filter(Boolean).join(' ') || '-'}`;
      if (unitEl) unitEl.textContent = compact(row.dataset.csbTransferUnit || '-') || '-';
      if (routeEl) routeEl.textContent = `${origin || '-'} -> ${destination || '-'}${extra ? ` · ${extra}` : ''}`;
      if (originalEl) originalEl.innerHTML = renderOriginalDrivers(payload);

      if (!listEl) return;
      if (!entries.length) {
        listEl.innerHTML = '<div class="csb-driver-history-empty">No hay cambios de conductor registrados para este viaje.</div>';
        return;
      }

      listEl.innerHTML = entries.slice().reverse().map((entry, index) => `
        <article class="csb-driver-history-item">
          <div class="csb-driver-history-item-head">
            <span>${escapeHtml(driverHistoryAction(entry.accion))}</span>
            <strong>${escapeHtml(formatHistoryDate(entry.fecha))}</strong>
          </div>
          <div class="csb-driver-history-grid">
            <div>
              <span>Usuario</span>
              <strong>${escapeHtml(compact(entry.usuario || `Usuario #${entry.usuario_id || '-'}`) || '-')}</strong>
            </div>
            <div>
              <span>Conductor afectado</span>
              <strong>${escapeHtml(compact(entry.conductor_label || '-') || '-')}</strong>
            </div>
            <div>
              <span>Posicion</span>
              <strong>${entry.accion === 'intercambiar_orden_conductores' ? '01 &harr; 02' : escapeHtml(String(Number(entry.conductor_index ?? index) + 1).padStart(2, '0'))}</strong>
            </div>
          </div>
          <div class="csb-driver-history-change">
            <div>
              <span>Antes</span>
              <p>${escapeHtml(compact(entry.texto_anterior || '-') || '-')}</p>
            </div>
            <div>
              <span>Despues</span>
              <p>${escapeHtml(compact(entry.texto_nuevo || '-') || '-')}</p>
            </div>
          </div>
        </article>
      `).join('');
    };

    document.addEventListener('click', (event) => {
      const button = event.target.closest('[data-csb-driver-history-open]');
      if (!button || button.disabled) return;
      const row = button.closest('[data-csb-row]');
      if (!row) return;
      renderHistory(row);
      modal.show();
    });

    rows.forEach((row) => syncDriverHistoryButton(row));
  }

  function setupDriverSwap() {
    if (!canEdit || cfg.canSwapDrivers !== true) return;
    document.addEventListener('click', async (event) => {
      const button = event.target.closest('[data-csb-driver-swap]');
      if (!button || button.disabled || revisionBusy) return;
      const row = button.closest('[data-csb-row]');
      const lines = Array.from(row?.querySelectorAll('[data-csb-driver-line]') || []);
      if (lines.length !== 2) return;
      const token = row.dataset.csbDriverOrderToken || '';
      revisionBusy = true;
      const unlock = lockRevisionControls();
      const originalHtml = button.innerHTML;
      try {
        const message = 'Intercambiar conductor 1 y conductor 2? Sus pagos, estados y observaciones se moveran con cada persona. El cambio se guardara inmediatamente.';
        const confirmed = window.N360Dialog?.confirm
          ? await window.N360Dialog.confirm(message, { title: 'Intercambiar conductores', confirmText: 'Intercambiar', cancelText: 'Cancelar' })
          : window.confirm(message);
        if (!confirmed) return;
        button.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>';
        const fd = new FormData();
        fd.append('csrf', csrf);
        fd.append('action', 'swap_drivers');
        fd.append('id', row.dataset.csbRow);
        fd.append('expected_order_token', token);
        const res = await fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        const json = await res.json();
        if (!json.ok) throw new Error(json.message || 'No se pudo intercambiar los conductores.');
        lines[0].before(lines[1]);
        [lines[1], lines[0]].forEach((line, index) => {
          line.dataset.csbDriverIndex = String(index);
          const edit = line.querySelector('[data-csb-driver-edit]');
          if (edit) edit.dataset.csbDriverIndex = String(index);
        });
        row.dataset.csbDriverOrderToken = json.data.driver_order_token;
        setDriverHistoryPayload(row, json.data.driver_history);
        syncControlImpact(row, json.data.importes_control);
        applyScreenFilters();
        showNotice(json.message || 'Orden de conductores guardado.', true);
      } catch (error) {
        showNotice(error.message || 'No se pudo intercambiar los conductores.', false);
      } finally {
        unlock();
        revisionBusy = false;
        button.innerHTML = originalHtml;
        syncStateButtons(row, codeInput(row, 'estado')?.value || row.dataset.csbDbRevision);
        syncDriverHistoryButton(row);
        syncBulkBar();
      }
    });
  }

  function setupDriverEditor() {
    if (!canEdit) return;
    const modalEl = document.getElementById('csbDriverModal');
    if (!modalEl || !window.bootstrap) return;

    const modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
    const titleEl = modalEl.querySelector('[data-csb-driver-modal-title]');
    const statusEl = modalEl.querySelector('[data-csb-driver-status]');
    const currentLabelEl = modalEl.querySelector('[data-csb-driver-current-label]');
    const currentEl = modalEl.querySelector('[data-csb-driver-current]');
    const searchInput = modalEl.querySelector('[data-csb-driver-search]');
    const listEl = modalEl.querySelector('[data-csb-driver-list]');
    const saveButton = modalEl.querySelector('[data-csb-driver-save]');
    if (!currentEl || !searchInput || !listEl || !saveButton) return;

    const setSaveLabel = (text) => {
      const label = modalEl.querySelector('[data-csb-driver-save-label]');
      if (label) label.textContent = text;
    };

    let state = {
      mode: 'edit',
      row: null,
      line: null,
      index: -1,
      token: '',
      selected: null
    };

    const existingDriverTexts = () => {
      if (!state.row) return [];
      return Array.from(state.row.querySelectorAll('[data-csb-driver-line] [data-csb-driver-text]'))
        .map((el) => compact(el.textContent).toLowerCase())
        .filter(Boolean);
    };

    const renderList = () => {
      const term = compact(searchInput.value).toLowerCase();
      const existing = existingDriverTexts();
      const matches = conductores
        .filter((driver) => {
          if (state.mode === 'add') {
            const display = driverDisplay(driver);
            if (existing.includes(compact(display.title).toLowerCase())) return false;
          }
          if (!term) return true;
          return [
            driver.label,
            driver.conductor,
            driver.dni,
            driver.licencia
          ].map(compact).join(' ').toLowerCase().includes(term);
        })
        .slice(0, 80);

      if (!matches.length) {
        listEl.innerHTML = '<div class="csb-driver-empty">No se encontraron conductores disponibles.</div>';
        return;
      }

      listEl.innerHTML = matches.map((driver) => {
        const display = driverDisplay(driver);
        const selected = state.selected && Number(state.selected.id) === Number(driver.id);
        return `<button type="button" class="csb-driver-choice ${selected ? 'is-selected' : ''} ${display.inactive ? 'is-inactive' : ''}" data-csb-driver-choice="${Number(driver.id)}">
          <strong>${escapeHtml(display.title || 'Conductor sin nombre')}</strong>
          <span>${escapeHtml(display.meta || 'Sin DNI ni licencia registrada')}</span>
        </button>`;
      }).join('');
    };

    const openDriverModal = ({ mode, row, line = null, index = -1 }) => {
      if (!row || revisionBusy) return;
      if (!canEditDrivers(row)) {
        showNotice(`Solo puedes ${mode === 'add' ? 'agregar' : 'editar'} conductores en viajes guardados como OBSERVADO, TRANSBORDO o TRANSBORDADO.`, false);
        return;
      }
      if (!conductores.length) {
        showNotice('No hay conductores disponibles.', false);
        return;
      }

      if (mode === 'add') {
        const driverLines = row.querySelectorAll('[data-csb-driver-line]');
        if (driverLines.length >= 2) {
          showNotice('El viaje ya tiene dos conductores asignados.', false);
          return;
        }
      }

      state = { mode, row, line, index, token: row.dataset.csbDriverOrderToken || '', selected: null };
      if (statusEl) statusEl.textContent = row.dataset.csbDbRevision;
      if (titleEl) titleEl.textContent = mode === 'add' ? 'Agregar conductor al consolidado' : 'Editar conductor del consolidado';
      if (currentLabelEl) currentLabelEl.textContent = mode === 'add' ? 'Conductor ya asignado' : 'Conductor actual';
      setSaveLabel(mode === 'add' ? 'Agregar conductor' : 'Guardar conductor');

      if (mode === 'add') {
        currentEl.textContent = compact(row.querySelector('[data-csb-driver-text]')?.textContent || 'Sin conductor asignado');
      } else {
        currentEl.textContent = compact(line?.querySelector('[data-csb-driver-text]')?.textContent || 'Sin conductor asignado');
      }

      searchInput.value = '';
      saveButton.disabled = true;
      renderList();
      document.querySelector('[data-csb-notice]')?.classList.remove('is-visible');
      modal.show();
      setTimeout(() => searchInput.focus(), 180);
    };

    listEl.addEventListener('click', (event) => {
      if (revisionBusy) return;
      const choice = event.target.closest('[data-csb-driver-choice]');
      if (!choice) return;
      const id = Number(choice.dataset.csbDriverChoice || 0);
      state.selected = conductores.find((driver) => Number(driver.id) === id) || null;
      saveButton.disabled = !state.selected;
      renderList();
    });

    searchInput.addEventListener('input', renderList);

    document.addEventListener('click', (event) => {
      const editButton = event.target.closest('[data-csb-driver-edit]');
      if (editButton) {
        if (editButton.disabled) return;
        const row = editButton.closest('[data-csb-row]');
        const line = editButton.closest('[data-csb-driver-line]');
        const index = Number(editButton.dataset.csbDriverIndex ?? line?.dataset.csbDriverIndex ?? -1);
        if (!row || !line || index < 0) return;
        openDriverModal({ mode: 'edit', row, line, index });
        return;
      }

      const addButton = event.target.closest('[data-csb-driver-add]');
      if (addButton) {
        if (addButton.disabled) return;
        const row = addButton.closest('[data-csb-row]');
        if (!row) return;
        openDriverModal({ mode: 'add', row });
      }
    });

    saveButton.addEventListener('click', async () => {
      if (!state.row || !state.selected || revisionBusy) return;
      if (state.mode === 'edit' && !state.line) return;

      const originalHtml = saveButton.innerHTML;
      const fd = new FormData();
      fd.append('csrf', csrf);
      fd.append('action', state.mode === 'add' ? 'add_driver' : 'update_driver');
      fd.append('id', state.row.dataset.csbRow || '');
      fd.append('expected_order_token', state.token);
      if (state.mode === 'edit') {
        fd.append('driver_index', String(state.index));
      }
      fd.append('driver_id', String(state.selected.id));

      revisionBusy = true;
      const unlock = lockRevisionControls();
      const dismiss = Array.from(modalEl.querySelectorAll('[data-bs-dismiss]'));
      dismiss.forEach((button) => { button.disabled = true; });
      saveButton.disabled = true;
      saveButton.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Guardando';

      let saved = false;
      try {
        const res = await fetch(endpoint, {
          method: 'POST',
          body: fd,
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const json = await res.json();
        if (!json.ok) {
          throw new Error(json.message || (state.mode === 'add' ? 'No se pudo agregar el conductor.' : 'No se pudo actualizar el conductor.'));
        }

        const driverLabel = json.data?.driver_label || state.selected.label || state.selected.conductor || '';
        const driverDni = compact(json.data?.driver_dni || state.selected.dni || '');
        const driverLicense = compact(json.data?.driver_license || state.selected.licencia || '');

        if (state.mode === 'add') {
          const driversBox = state.row.querySelector('[data-csb-drivers]');
          const addButton = driversBox?.querySelector('[data-csb-driver-add]');
          const index = Number(json.data?.driver_index ?? driversBox?.querySelectorAll('[data-csb-driver-line]').length ?? 0);
          if (driversBox) {
            driversBox.querySelectorAll('.csb-driver-line--empty').forEach((emptyLine) => emptyLine.remove());
            const line = document.createElement('span');
            line.className = 'csb-driver-line';
            line.dataset.csbDriverLine = '';
            line.dataset.csbDriverIndex = String(index);
            line.dataset.csbDriverDni = driverDni;
            line.dataset.csbDriverLicense = driverLicense;
            line.innerHTML = `
              <span data-csb-driver-text>${escapeHtml(driverLabel)}</span>
              <button type="button" class="csb-driver-edit" data-csb-driver-edit data-csb-driver-index="${index}" title="Editar conductor" aria-label="Editar conductor">
                <i class="bi bi-pencil-square"></i>
              </button>`;
            if (addButton) {
              driversBox.insertBefore(line, addButton);
            } else {
              driversBox.appendChild(line);
            }
          }
        } else {
          const target = state.line.querySelector('[data-csb-driver-text]');
          if (target) target.textContent = driverLabel;
          state.line.dataset.csbDriverDni = driverDni;
          state.line.dataset.csbDriverLicense = driverLicense;
        }

        state.row.dataset.csbDriverOrderToken = json.data.driver_order_token;
        if (json.data?.driver_history) {
          setDriverHistoryPayload(state.row, json.data.driver_history);
        }
        showNotice(json.message || (state.mode === 'add' ? 'Conductor agregado.' : 'Conductor actualizado.'), true);
        saved = true;
      } catch (error) {
        showNotice(error.message || (state.mode === 'add' ? 'No se pudo agregar el conductor.' : 'No se pudo actualizar el conductor.'), false);
        saveButton.disabled = false;
      } finally {
        unlock();
        revisionBusy = false;
        dismiss.forEach((button) => { button.disabled = false; });
        if (state.row) {
          syncStateButtons(state.row, codeInput(state.row, 'estado')?.value || state.row.dataset.csbDbRevision);
          syncDriverHistoryButton(state.row);
        }
        syncBulkBar();
        saveButton.innerHTML = originalHtml;
        if (saved) modal.hide();
      }
    });

    modalEl.addEventListener('hide.bs.modal', (event) => {
      if (revisionBusy) event.preventDefault();
    });

    modalEl.addEventListener('hidden.bs.modal', () => {
      state = { mode: 'edit', row: null, line: null, index: -1, token: '', selected: null };
      if (titleEl) titleEl.textContent = 'Editar conductor del consolidado';
      if (currentLabelEl) currentLabelEl.textContent = 'Conductor actual';
      setSaveLabel('Guardar conductor');
      currentEl.textContent = 'Sin seleccionar';
      searchInput.value = '';
      listEl.innerHTML = '';
      saveButton.disabled = true;
    });
  }
  function setupTransferTrip() {
    if (!canEdit) return;
    const modalEl = document.getElementById('csbTransferModal');
    const form = modalEl?.querySelector('[data-csb-transfer-form]');
    if (!modalEl || !form || !window.bootstrap) return;

    const modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
    const saveButton = form.querySelector('[data-csb-transfer-save]');
    const sourceIdInput = form.querySelector('[name="source_id"]');
    const sourceUnitEl = modalEl.querySelector('[data-csb-transfer-source-unit]');
    const sourceIdEl = modalEl.querySelector('[data-csb-transfer-source-id]');
    const sourceDateTimeEl = modalEl.querySelector('[data-csb-transfer-source-datetime]');
    const sourceServiceEl = modalEl.querySelector('[data-csb-transfer-source-service]');
    const sourceRouteEl = modalEl.querySelector('[data-csb-transfer-source-route]');
    const counterpartTitle = modalEl.querySelector('[data-csb-transfer-counterpart-title]');
    const counterpartRole = modalEl.querySelector('[data-csb-transfer-counterpart-role]');
    const origin = form.querySelector('[name="idorigen"]');
    const destination = form.querySelector('[name="iddestino"]');
    const routes = form.querySelector('[name="ruta_ids[]"]');
    const unit = form.querySelector('[name="idplaca"]');
    let sourceRow = null;

    const selectedRoutes = () => Array.from(routes?.selectedOptions || [])
      .map((option) => String(option.value || ''))
      .filter(Boolean);

    const currentRole = () => String(form.querySelector('[name="source_role"]:checked')?.value || 'TRANSBORDADO').toUpperCase();

    const syncRole = () => {
      const sourceRole = currentRole();
      const relatedRole = sourceRole === 'TRANSBORDADO' ? 'TRANSBORDO' : 'TRANSBORDADO';
      if (counterpartRole) counterpartRole.textContent = relatedRole;
      if (counterpartTitle) {
        counterpartTitle.textContent = relatedRole === 'TRANSBORDO'
          ? 'Unidad que realizó el TRANSBORDO'
          : 'Unidad que fue TRANSBORDADA';
      }
      modalEl.querySelectorAll('.csb-transfer-role-card').forEach((card) => {
        const input = card.querySelector('input[type="radio"]');
        card.classList.toggle('is-selected', !!input?.checked);
      });
    };

    const validateTransfer = () => {
      const origen = String(origin?.value || '');
      const destino = String(destination?.value || '');
      const idPlaca = String(unit?.value || '');
      const sourceIdPlaca = String(sourceRow?.dataset.csbTransferIdplaca || '');
      const rutaIds = selectedRoutes();

      if (idPlaca && sourceIdPlaca && idPlaca === sourceIdPlaca) {
        return 'La unidad relacionada debe ser diferente a la unidad seleccionada.';
      }
      if (origen && destino && origen === destino) {
        return 'El origen y destino no pueden ser iguales.';
      }
      if (origen && rutaIds.includes(origen)) {
        return 'Las rutas intermedias no deben repetir el origen.';
      }
      if (destino && rutaIds.includes(destino)) {
        return 'Las rutas intermedias no deben repetir el destino.';
      }
      return '';
    };

    form.querySelectorAll('[name="source_role"]').forEach((radio) => radio.addEventListener('change', syncRole));
    [origin, destination, routes, unit].forEach((field) => field?.addEventListener('change', () => {
      const message = validateTransfer();
      if (message) showNotice(message, false);
    }));

    document.addEventListener('click', (event) => {
      const button = event.target.closest('[data-csb-transfer-open]');
      if (!button) return;

      const row = button.closest('[data-csb-row]');
      if (!row) return;

      const estado = String(row.dataset.csbDbRevision || '').toUpperCase();
      if (revisionBusy || dirtyRows().length) {
        showNotice('Guarda o cancela los cambios pendientes antes de registrar un transbordo.', false);
        return;
      }
      if (estado === 'TRANSBORDADO' || estado === 'TRANSBORDO') {
        showNotice(`Este viaje ya está marcado como ${estado}.`, false);
        return;
      }

      sourceRow = row;
      form.reset();
      if (sourceIdInput) sourceIdInput.value = row.dataset.csbRow || '';

      const sourceId = row.dataset.csbRow || '0';
      const unitLabel = compact(row.dataset.csbTransferUnit || 'Unidad sin identificar');
      const date = compact(row.dataset.csbTransferDate || cfg.fechaOperativa || '');
      const hour = compact(row.dataset.csbTransferHour || '');
      const service = compact(row.dataset.csbTransferService || '-');
      const originLabel = compact(row.dataset.csbTransferOrigin || '-');
      const destinationLabel = compact(row.dataset.csbTransferDestination || '-');
      const routeExtra = compact(row.dataset.csbTransferRoute || '');

      if (sourceUnitEl) sourceUnitEl.textContent = unitLabel;
      if (sourceIdEl) sourceIdEl.textContent = `#${sourceId}`;
      if (sourceDateTimeEl) sourceDateTimeEl.textContent = [date, hour].filter(Boolean).join(' · ') || '-';
      if (sourceServiceEl) sourceServiceEl.textContent = service || '-';
      if (sourceRouteEl) {
        sourceRouteEl.textContent = `${originLabel} → ${destinationLabel}${routeExtra ? ` · ${routeExtra}` : ''}`;
      }

      // La fecha y los datos superiores salen de la fila ya cargada; no se hace consulta al abrir.
      // Como ayuda operativa, heredamos únicamente el destino final. El origen del transbordo se registra manualmente.
      if (destination) destination.value = String(row.dataset.csbTransferIddestino || '');
      if (origin) origin.value = '';
      if (routes) Array.from(routes.options).forEach((option) => { option.selected = false; });

      syncRole();
      modal.show();
      window.setTimeout(() => form.querySelector('[name="hora_salida"]')?.focus(), 180);
    });

    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (!sourceRow) {
        showNotice('No se encontró el viaje seleccionado.', false);
        return;
      }

      const validation = validateTransfer();
      if (validation) {
        showNotice(validation, false);
        return;
      }

      const originalHtml = saveButton?.innerHTML || '';
      const fd = new FormData(form);
      fd.append('csrf', csrf);
      fd.append('action', 'create_transfer_trip');

      if (saveButton) {
        saveButton.disabled = true;
        saveButton.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Registrando...';
      }

      try {
        const res = await fetch(endpoint, {
          method: 'POST',
          body: fd,
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const json = await res.json();
        if (!json.ok) {
          throw new Error(json.message || 'No se pudo registrar el transbordo.');
        }

        modal.hide();
        showNotice(json.message || 'Transbordo registrado correctamente.', true);
        const redirect = json.data?.redirect || '';
        window.setTimeout(() => {
          if (redirect) window.location.href = redirect;
          else window.location.reload();
        }, 700);
      } catch (error) {
        showNotice(error.message || 'No se pudo registrar el transbordo.', false);
      } finally {
        if (saveButton) {
          saveButton.disabled = false;
          saveButton.innerHTML = originalHtml;
        }
      }
    });

    modalEl.addEventListener('hidden.bs.modal', () => {
      sourceRow = null;
      form.reset();
      if (sourceIdInput) sourceIdInput.value = '';
      if (sourceUnitEl) sourceUnitEl.textContent = 'Sin seleccionar';
      if (sourceIdEl) sourceIdEl.textContent = '#0';
      if (sourceDateTimeEl) sourceDateTimeEl.textContent = '-';
      if (sourceServiceEl) sourceServiceEl.textContent = '-';
      if (sourceRouteEl) sourceRouteEl.textContent = '-';
      syncRole();
    });
  }

  function setupManualTrip() {
    if (!canEdit) return;
    const open = document.querySelector('[data-csb-manual-open]');
    const modalEl = document.getElementById('csbManualTripModal');
    const form = modalEl?.querySelector('[data-csb-manual-form]');
    if (!open || !modalEl || !form || !window.bootstrap) return;

    const modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
    const saveButton = form.querySelector('[data-csb-manual-save]');
    const operativeDate = form.querySelector('[name="fecha_operativa"]');
    const departureTime = form.querySelector('[name="hora_salida"]');
    const realDeparture = form.querySelector('[data-csb-manual-real-departure]');
    const origin = form.querySelector('[name="idorigen"]');
    const destination = form.querySelector('[name="iddestino"]');
    const routes = form.querySelector('[name="ruta_ids[]"]');

    const selectedRoutes = () => Array.from(routes?.selectedOptions || [])
      .map((option) => String(option.value || ''))
      .filter(Boolean);

    const validateManual = () => {
      const origen = String(origin?.value || '');
      const destino = String(destination?.value || '');
      const rutaIds = selectedRoutes();
      if (origen && destino && origen === destino) {
        return 'El origen y destino no pueden ser iguales.';
      }
      if (origen && rutaIds.includes(origen)) {
        return 'Las rutas intermedias no deben repetir el origen.';
      }
      if (destino && rutaIds.includes(destino)) {
        return 'Las rutas intermedias no deben repetir el destino.';
      }
      return '';
    };

    const softValidate = () => {
      const message = validateManual();
      if (message) showNotice(message, false);
    };

    const updateRealDeparture = () => {
      if (!realDeparture) return;
      realDeparture.textContent = '-';
      if (!operativeDate?.value || !departureTime?.value
          || !operativeDate.validity.valid || !departureTime.validity.valid) return;

      // Use UTC only for calendar arithmetic, independently of the browser's timezone.
      const realDate = new Date(`${operativeDate.value}T00:00:00Z`);
      if (Number.isNaN(realDate.getTime())) return;
      const time = departureTime.value.slice(0, 5);
      if (time < '05:00') realDate.setUTCDate(realDate.getUTCDate() + 1);
      realDeparture.textContent = `${formatIsoDate(realDate.toISOString().slice(0, 10))} ${time}`;
    };

    [operativeDate, departureTime].forEach((field) => {
      field?.addEventListener('input', updateRealDeparture);
      field?.addEventListener('change', updateRealDeparture);
    });
    updateRealDeparture();
    [origin, destination, routes].forEach((field) => field?.addEventListener('change', softValidate));

    open.addEventListener('click', () => {
      document.querySelector('[data-csb-notice]')?.classList.remove('is-visible');
      if (revisionBusy || dirtyRows().length) {
        showNotice('Guarda o cancela los cambios pendientes antes de registrar un viaje manual.', false);
        return;
      }
      updateRealDeparture();
      modal.show();
      window.setTimeout(() => form.querySelector('[name="hora_salida"]')?.focus(), 180);
    });

    form.addEventListener('submit', async (event) => {
      event.preventDefault();

      const validation = validateManual();
      if (validation) {
        showNotice(validation, false);
        return;
      }

      const originalHtml = saveButton?.innerHTML || '';
      if (saveButton?.disabled) return;
      if (saveButton) saveButton.disabled = true;
      let contractAuthorization = { ok: true, password: '' };
      try {
        if (window.N360Contracts) contractAuthorization = await window.N360Contracts.authorizeManual(form);
      } catch (error) { if (saveButton) saveButton.disabled = false; showNotice(error.message, false); return; }
      if (!contractAuthorization.ok) { if (saveButton) saveButton.disabled = false; return; }
      const fd = new FormData(form);
      fd.append('contrato_autorizacion', contractAuthorization.password);
      fd.append('contrato_csrf', window.N360Contracts?.csrf() || '');
      fd.append('csrf', csrf);
      fd.append('action', 'create_manual_trip');

      if (saveButton) {
        saveButton.disabled = true;
        saveButton.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Guardando...';
      }

      try {
        const res = await fetch(endpoint, {
          method: 'POST',
          body: fd,
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const json = await res.json();
        if (!json.ok) {
          throw new Error(json.message || 'No se pudo registrar el viaje manual.');
        }

        modal.hide();
        showNotice(json.message || 'Viaje manual registrado.', true);
        const redirect = json.data?.redirect || '';
        window.setTimeout(() => {
          if (redirect) window.location.href = redirect;
          else window.location.reload();
        }, 700);
      } catch (error) {
        showNotice(error.message || 'No se pudo registrar el viaje manual.', false);
      } finally {
        if (saveButton) {
          saveButton.disabled = false;
          saveButton.innerHTML = originalHtml;
        }
      }
    });

    modalEl.addEventListener('hidden.bs.modal', () => {
      if (modalEl.dataset.contractAuthorizing) return;
      form.reset();
      if (operativeDate && (cfg.fechaInicio || cfg.fechaOperativa)) operativeDate.value = cfg.fechaInicio || cfg.fechaOperativa;
      updateRealDeparture();
    });
  }
  function setupCalendar() {
    const open = document.querySelector('[data-csb-calendar-open]');
    const modalEl = document.getElementById('csbCalendarModal');
    const monthInput = modalEl?.querySelector('[data-csb-calendar-month]');
    const grid = modalEl?.querySelector('[data-csb-calendar-grid]');
    if (!open || !modalEl || !monthInput || !grid || !window.bootstrap) return;

    const modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
    const weekdays = ['Dom', 'Lun', 'Mar', 'Mie', 'Jue', 'Vie', 'Sab'];

    const loadCalendar = async () => {
      const month = monthInput.value || new Date().toISOString().slice(0, 7);
      const fd = new FormData();
      fd.append('csrf', csrf);
      fd.append('action', 'calendar_counts');
      fd.append('month', month);

      grid.innerHTML = '<div class="csb-calendar-loading">Cargando calendario...</div>';
      try {
        const res = await fetch(endpoint, {
          method: 'POST',
          body: fd,
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const json = await res.json();
        if (!json.ok) throw new Error(json.message || 'No se pudo cargar el calendario.');
        renderCalendar(month, json.data?.counts || {});
      } catch (error) {
        grid.innerHTML = `<div class="csb-calendar-loading">${compact(error.message || 'No se pudo cargar el calendario.')}</div>`;
      }
    };

    const renderCalendar = (month, counts) => {
      const [year, monthNumber] = month.split('-').map(Number);
      const first = new Date(year, monthNumber - 1, 1);
      const last = new Date(year, monthNumber, 0);
      const selectedRevisions = document.querySelectorAll('[data-csb-revision-filter] input:checked');
      let html = weekdays.map((day) => `<div class="csb-calendar-weekday">${day}</div>`).join('');

      for (let i = 0; i < first.getDay(); i += 1) {
        html += '<div class="csb-calendar-empty" aria-hidden="true"></div>';
      }

      for (let day = 1; day <= last.getDate(); day += 1) {
        const date = `${year}-${String(monthNumber).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
        const total = Number(counts[date] || 0);
        const cls = total > 0 ? 'csb-calendar-day has-data' : 'csb-calendar-day';
        const query = new URLSearchParams({ fecha_inicio: date, fecha_fin: date });
        selectedRevisions.forEach((input) => query.append(input.name, input.value));
        html += `<a class="${cls}" href="${escapeHtml(`${endpoint}?${query}`)}">
          <strong>${day}</strong>
          <span>${total ? `${total} programaciones` : 'Sin datos'}</span>
        </a>`;
      }

      grid.innerHTML = html;
    };

    open.addEventListener('click', () => {
      modal.show();
      loadCalendar();
    });
    monthInput.addEventListener('change', loadCalendar);
  }

  document.querySelectorAll('[data-csb-save]').forEach((button) => {
    button.addEventListener('click', () => saveRow(button));
  });
  document.querySelectorAll('[data-csb-state-option]').forEach((button) => {
    button.addEventListener('click', () => {
      if (!canEdit) return;
      const row = button.closest('[data-csb-row]');
      if (!row) return;
      syncStateButtons(row, button.dataset.csbStateOption || 'PENDIENTE');
      syncBulkBar();
    });
  });
  rows.forEach((row) => {
    if (row.dataset.csbControlReady === '1') {
      syncControlImpact(row, rowControlAmounts(row));
    }
    syncStateButtons(row, row.querySelector('[data-csb-field="estado"]')?.value || 'PENDIENTE');
    const initialDuplicate = row.dataset.csbHojarutaDuplicate === '1';
    syncHojaRutaState(row, row.dataset.csbHasHojaruta === '1');
    if (initialDuplicate) {
      setHojaRutaValidation(row, 'duplicate');
    }
    if (row.dataset.csbPhysicalCodeDuplicate === '1') setCodeValidation(row, 'hojaruta_fisica_codigo', 'duplicate');

    codeFields.forEach((field) => {
      const input = codeInput(row, field);
      if (!canEdit || !input || input.disabled) return;
      input.addEventListener('input', () => queueCodeValidation(row, field));
      input.addEventListener('blur', () => queueCodeValidation(row, field, true));
      if (field === 'hojaruta_fisica_codigo' && row.dataset.csbPhysicalCodeDuplicate !== '1') validateLocalCode(row, field);
    });
  });
  document.querySelector('[data-csb-export-pdf]')?.addEventListener('click', exportPdf);
  document.querySelector('[data-csb-export-route-pdf]')?.addEventListener('click', exportRoutePdf);
  document.querySelector('[data-csb-export-bus-excel]')?.addEventListener('click', exportBusExcel);
  setupRevisionFilter();
  setupScreenFilters();
  setupBulkRevision();
  setupHojaRutaSort();
  setupHojaRutaList();
  setupOperationalSummary();
  setupDriverHistoryModal();
  setupDriverSwap();
  setupDriverEditor();
  setupTransferTrip();
  setupManualTrip();
  setupCalendar();
})();
