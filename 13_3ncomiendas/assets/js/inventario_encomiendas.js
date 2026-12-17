(() => {
  'use strict';
  const root = document.querySelector('[data-enc-inventory]');
  const rowsScript = document.getElementById('encInventoryRows');
  if (!root || !rowsScript) return;
  try {
  const rows = JSON.parse(rowsScript.textContent);
  const labels = JSON.parse(document.getElementById('encInventoryColumns').textContent);
  const element = document.getElementById('encInventoryModal');
  const body = root.querySelector('[data-inventory-modal-body]');
  const title = document.getElementById('encInventoryModalTitle');
  const historyCache = new Map();
  const historyRequests = new Map();
  const olderHistoryRequests = new Map();
  const expandedHistory = new Map();
  const reviewDrafts = new Map();
  let activeId = 0;
  let activeMode = '';
  let modalOpener = null;
  const node = (tag, text, cls) => {
    const result = document.createElement(tag);
    if (text !== undefined) result.textContent = text;
    if (cls) result.className = cls;
    return result;
  };
  const valueText = (value, key) => {
    if (value === null || value === undefined || value === '') return '-';
    if (key === 'total' || key === 'importe_cobrado') {
      const parts = /^(-?)(\d+)(?:\.(\d+))?$/.exec(String(value));
      if (!parts) return `S/ ${String(value)}`;
      let fraction = (parts[3] || '').padEnd(2, '0');
      while (fraction.length > 2 && fraction.endsWith('0')) fraction = fraction.slice(0, -1);
      return `S/ ${parts[1]}${parts[2].replace(/\B(?=(\d{3})+(?!\d))/g, ',')}.${fraction}`;
    }
    if (key === 'activo') return Number(value) ? 'Sí' : 'No';
    if (['fecha', 'fecha_creacion_externa', 'fecha_cobro_externa'].includes(key) && /^\d{4}-\d{2}-\d{2}$/.test(value)) return value.split('-').reverse().join('/');
    return String(value);
  };
  const config = JSON.parse(document.getElementById('encInventoryConfig').textContent);
  if (config.load_error) Object.keys(rows).forEach(id => { delete rows[id]; });
  rowsScript.remove();
  const filterForm = root.querySelector('[data-inventory-filters]');
  const searchForm = root.querySelector('[data-inventory-search]');
  const tableBody = root.querySelector('.enc-inventory-table tbody');
  const paymentPanel = root.querySelector('[data-inventory-payment]');
  const pagers = Array.from(root.querySelectorAll('[data-inventory-pager]'));
  const excelButton = root.querySelector('[data-inventory-excel]');
  const exportStatus = root.querySelector('[data-inventory-export-status]');
  const trackingStatus = root.querySelector('[data-tracking-status]');
  const pageSize = config.filters.por_pagina;
  const missing = '__N360_SIN_DATO__';
  const filterFields = ['tipo_envio', 'pago', 'tipo_pago', 'seguimiento', 'estatus', 'revision'];
  const multiFields = { sucursal: 'Sucursal de origen informada', oficina_destino: 'Oficina de destino' };
  const screenInput = filterForm.elements.texto_pantalla;
  const normalize = value => String(value ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('es').trim();
  const screenFields = ['tipo_origen', 'codigo_envio', 'doc_fiscal', 'codigo_control', 'remitente', 'destinatario', 'origen', 'destino', 'sucursal', 'oficina_destino', 'seguimiento_visible', 'estatus', 'estado_pago_visible', 'tipo_pago_visible', 'revision_estado', 'referencia_envio', 'guia_remision', 'numero_operacion', 'fecha', 'total', 'importe_cobrado', 'articulos'];
  const indexRecord = record => {
    const row = record.row;
    row.seguimiento_visible = row.seguimiento_manual ?? row.seguimiento;
    row.estado_pago_visible = row.estado_pago_manual ?? row.estado_pago;
    row.tipo_pago_visible = row.tipo_pago_manual ?? row.tipo_pago;
    record.screenText = normalize([...screenFields.map(field => row[field]), valueText(row.fecha, 'fecha')].join(' '));
    return record;
  };
  const sedeNames = new Map(config.sedes.map(sede => [String(sede.id), sede.nombre]));
  // Las claves numéricas del JSON se reordenan en JS; conservar fecha/ID descendentes del SQL.
  const records = Object.values(rows).sort((a, b) => String(b.fecha || '').localeCompare(String(a.fecha || '')) || Number(b.id) - Number(a.id)).map(row => {
    const ids = [...new Set(['sede_sucursal_id', 'sede_oficina_destino_id', 'sede_origen_id', 'sede_destino_id']
      .map(key => Number(row[key])).filter(id => id > 0))].map(String);
    return indexRecord({ row, sedeIds: ids, modality: /^(CE|CP)-/i.exec(row.codigo_envio || '')?.[1].toUpperCase() || 'OTRO' });
  });
  const trackingReady = records.length > 0 && 'seguimiento_manual' in records[0].row;
  root.querySelector('[data-tracking-notice]').hidden = trackingReady || !records.some(({ row }) => row.tipo_origen === 'KUPOS');
  const fieldMap = { pago: 'estado_pago_visible', tipo_pago: 'tipo_pago_visible', seguimiento: 'seguimiento_visible', estatus: 'estatus' };
  const numberText = value => Number(value).toLocaleString('es-PE');
  let filtered = [];
  let page = Math.max(1, Number(root.dataset.initialPage) || 1);
  const selectOption = (select, value, label) => { const option = node('option', label); option.value = value; select.append(option); };
  const selectFilterValue = (select, value) => {
    if (value && !Array.from(select.options).some(option => option.value === value)) selectOption(select, value, value === missing ? 'Sin informar' : value);
    select.value = value;
  };
  const fillOptions = (filter, field) => {
    const select = filterForm.elements[filter];
    const selected = select.value;
    select.options.length = 1;
    const values = [...new Set(records.map(({ row }) => row[field]).filter(value => value !== null && value !== ''))];
    values.sort((a, b) => String(a).localeCompare(String(b), 'es', { sensitivity: 'base' }));
    values.forEach(value => selectOption(select, String(value), String(value)));
    if (records.some(({ row }) => row[field] === null || row[field] === '')) selectOption(select, missing, 'Sin informar');
    selectFilterValue(select, selected);
  };
  Object.entries(fieldMap).forEach(([filter, field]) => fillOptions(filter, field));
  filterFields.forEach(field => selectFilterValue(filterForm.elements[field], String(config.filters[field] ?? '')));
  filterForm.elements.archivados.checked = !!config.filters.archivados;
  screenInput.value = String(config.filters.texto_pantalla || '');
  const multiPickers = new Map();
  const closeMultiPickers = except => multiPickers.forEach(picker => { if (picker !== except) picker.close(); });
  const applyLocalFilters = () => { page = 1; render(); };
  Object.keys(multiFields).forEach(field => {
    const container = root.querySelector(`[data-inventory-multi=${field}]`);
    const trigger = container.querySelector('[data-multi-toggle]');
    const panel = container.querySelector('[data-multi-panel]');
    const search = container.querySelector('[data-multi-search]');
    const list = container.querySelector('[data-multi-list]');
    const count = container.querySelector('[data-multi-count]');
    const initial = config.filters[field] || [];
    const selected = new Set((Array.isArray(initial) ? initial : [initial]).map(String).filter(Boolean));
    const values = new Set(records.map(({ row }) => row[field]).filter(value => value !== null && value !== '').map(String));
    if (records.some(({ row }) => row[field] === null || row[field] === '')) values.add(missing);
    selected.forEach(value => values.add(value));
    const labelFor = value => value === missing ? 'Sin informar' : value;
    const choices = [...values].sort((a, b) => labelFor(a).localeCompare(labelFor(b), 'es', { sensitivity: 'base' })).map(value => {
      const label = node('label', undefined, 'enc-multi-option');
      const checkbox = node('input'); checkbox.type = 'checkbox'; checkbox.value = value; checkbox.checked = selected.has(value);
      label.append(checkbox, node('span', labelFor(value))); list.append(label);
      return { value, label, checkbox, text: normalize(labelFor(value)) };
    });
    const syncCount = () => {
      const values = [...selected]; count.textContent = values.length === 0 ? 'Todas' : values.length === 1 ? labelFor(values[0]) : `${values.length} seleccionadas`;
      container.classList.toggle('has-value', selected.size > 0); trigger.title = values.length ? values.map(labelFor).join(' / ') : 'Todas';
    };
    const searchOptions = () => {
      const query = normalize(search.value); let visible = 0;
      choices.forEach(choice => { choice.label.hidden = !choice.text.includes(query); if (!choice.label.hidden) visible++; });
      container.querySelector('[data-multi-empty]').hidden = visible > 0;
      container.querySelector('[data-multi-visible]').disabled = visible === 0;
    };
    const picker = {
      values: () => [...selected],
      text: () => selected.size ? [...selected].map(labelFor).join(' / ') : 'Todas',
      close: () => { panel.hidden = true; container.classList.remove('is-open'); trigger.setAttribute('aria-expanded', 'false'); },
      clear: (notify = true) => { selected.clear(); choices.forEach(choice => { choice.checkbox.checked = false; }); search.value = ''; searchOptions(); syncCount(); if (notify) applyLocalFilters(); }
    };
    multiPickers.set(field, picker);
    trigger.addEventListener('click', () => {
      if (!panel.hidden) { picker.close(); return; }
      closeMultiPickers(picker); search.value = ''; searchOptions(); panel.hidden = false; container.classList.add('is-open'); trigger.setAttribute('aria-expanded', 'true'); search.focus();
    });
    search.addEventListener('input', searchOptions);
    list.addEventListener('change', event => {
      if (event.target.type !== 'checkbox') return;
      const input = event.target; if (input.checked) selected.add(input.value); else selected.delete(input.value);
      syncCount(); applyLocalFilters();
    });
    container.querySelector('[data-multi-visible]').addEventListener('click', () => { choices.forEach(choice => { if (!choice.label.hidden) { selected.add(choice.value); choice.checkbox.checked = true; } }); syncCount(); applyLocalFilters(); });
    container.querySelector('[data-multi-clear]').addEventListener('click', () => picker.clear());
    container.addEventListener('keydown', event => { if (event.key === 'Escape') { picker.close(); trigger.focus(); event.stopPropagation(); } });
    container.addEventListener('focusout', event => {
      if (event.relatedTarget && !container.contains(event.relatedTarget)) picker.close();
    });
    syncCount(); searchOptions();
  });
  document.addEventListener('click', event => { if (!event.target.closest('[data-inventory-multi]')) closeMultiPickers(); });
  root.querySelector('.enc-filter-accordion').addEventListener('toggle', event => { if (!event.target.open) closeMultiPickers(); });
  const currentFilters = () => ({ ...Object.fromEntries(filterFields.map(field => [field, filterForm.elements[field].value])),
    ...Object.fromEntries([...multiPickers].map(([field, picker]) => [field, picker.values()])), texto_pantalla: screenInput.value.trim() });
  const syncLocation = values => {
    const url = new URL(location.href); url.search = '';
    Object.entries(config.search).forEach(([key, value]) => { if (value) url.searchParams.set(key, value); });
    Object.entries(values).forEach(([key, value]) => { if (Array.isArray(value)) value.forEach(item => url.searchParams.append(`${key}[]`, item)); else if (value) url.searchParams.set(key, value); });
    if (filterForm.elements.archivados.checked) url.searchParams.set('archivados', '1');
    if (page > 1) url.searchParams.set('pagina', page);
    window.history.replaceState(null, '', url);
    const state = root.querySelector('[data-inventory-search-state]'); state.replaceChildren();
    [...Object.entries(values), ['archivados', filterForm.elements.archivados.checked ? '1' : '']].forEach(([key, value]) => {
      const items = Array.isArray(value) ? value : value ? [value] : [];
      items.forEach(item => { const input = node('input'); input.type = 'hidden'; input.name = Array.isArray(value) ? `${key}[]` : key; input.value = item; state.append(input); });
    });
    root.querySelectorAll('[data-inventory-source]').forEach(link => {
      const source = new URL(url); source.searchParams.delete('pagina'); source.searchParams.delete('origen_registro');
      if (link.dataset.inventorySource) source.searchParams.set('origen_registro', link.dataset.inventorySource);
      link.href = source.toString();
    });
    const clear = new URL(url); ['buscar', 'desde', 'hasta', 'pagina'].forEach(key => clear.searchParams.delete(key));
    root.querySelector('[data-inventory-clear-search]').href = clear.toString();
  };
  const addText = (parent, tag, text, cls) => { const child = node(tag, text, cls); parent.append(child); return child; };
  const paymentStates = new Map([
    ['pagado', 'paid'],
    ['cobrado', 'paid'],
    ['cobrado en sistema', 'paid'],
    ['cobrado en origen', 'paid'],
    ['cobrado en destino', 'paid'],
    ['cobro a destino', 'pending'],
    ['cobro en destino', 'pending'],
    ['pendiente de cobro', 'pending'],
    ['pendiente por cobrar en destino', 'pending'],
    ['por cobrar en destino', 'pending']
  ]);
  const paymentStatus = row => paymentStates.get(normalize(row.estado_pago_visible).replace(/\s+/g, ' '))
    || paymentStates.get(normalize(row.tipo_pago_visible).replace(/\s+/g, ' '));
  const paymentAmount = value => {
    // Total es DECIMAL(18,4). Sumar en unidades de 0.0001 sol conserva toda su precisión.
    const parts = /^(-?)(\d+)(?:\.(\d{1,4}))?$/.exec(String(value ?? ''));
    return parts ? BigInt(`${parts[1]}${parts[2]}${(parts[3] || '').padEnd(4, '0')}`) : null;
  };
  const paymentMoney = amount => {
    const negative = amount < 0n;
    const digits = (negative ? -amount : amount).toString().padStart(5, '0');
    return valueText(`${negative ? '-' : ''}${digits.slice(0, -4)}.${digits.slice(-4)}`, 'total');
  };
  const paymentTotals = () => ({ shipments: 0, issued: 0n, paid: 0n, pending: 0n, paidCount: 0, pendingCount: 0 });
  const countPayment = (totals, amount, status) => {
    totals.shipments++;
    totals.issued += amount;
    if (status === 'paid') {
      totals.paidCount++;
      totals.paid += amount;
    } else if (status === 'pending') {
      totals.pendingCount++;
      totals.pending += amount;
    }
  };
  const percentFormat = new Intl.NumberFormat('es-PE', { style: 'percent', minimumFractionDigits: 1, maximumFractionDigits: 1 });
  const shipmentCount = count => `${numberText(count)} ${count === 1 ? 'envío' : 'envíos'}`;
  const renderPaymentSummary = matches => {
    const summary = paymentTotals();
    const offices = new Map();
    let missingAmounts = 0;
    matches.forEach(({ row }) => {
      if (row.tipo_origen !== 'KUPOS') return;
      const name = String(row.oficina_destino ?? '').trim().replace(/\s+/g, ' ');
      const key = name.toLocaleLowerCase('es');
      if (!offices.has(key)) offices.set(key, { name, ...paymentTotals() });
      const status = paymentStatus(row);
      const amount = paymentAmount(row.total);
      missingAmounts += Number(amount === null);
      countPayment(summary, amount ?? 0n, status);
      countPayment(offices.get(key), amount ?? 0n, status);
    });

    const message = paymentPanel.querySelector('[data-payment-status]');
    paymentPanel.querySelector('[data-payment-content]').hidden = !summary.shipments;
    message.hidden = !!summary.shipments;
    message.textContent = summary.shipments ? '' : config.load_error
      ? 'No se pudo calcular el resumen. Vuelve a buscar.' : 'No hay envíos Kupos para la consulta actual.';
    if (!summary.shipments) return;

    const updateCard = (key, amount, detail) => {
      paymentPanel.querySelector(`[data-payment-value=${key}]`).textContent = amount === null ? '—' : paymentMoney(amount);
      paymentPanel.querySelector(`[data-payment-detail=${key}]`).textContent = detail;
    };
    const countShare = (count, total) => `${shipmentCount(count)} · ${percentFormat.format(count / total)}`;
    updateCard('issued', summary.issued, shipmentCount(summary.shipments));
    updateCard('paid', summary.paid, countShare(summary.paidCount, summary.shipments));
    updateCard('pending', summary.pending, countShare(summary.pendingCount, summary.shipments));

    const ranking = Array.from(offices.values()).sort((a, b) => {
      if (a.pending !== b.pending) return a.pending > b.pending ? -1 : 1;
      return (a.name || 'Sin oficina informada').localeCompare(b.name || 'Sin oficina informada', 'es');
    });
    const leaders = ranking.filter(office => office.name && office.pending > 0n).slice(0, 2);
    [1, 2].forEach(rank => {
      const office = leaders[rank - 1];
      updateCard(`office${rank}`, office?.pending ?? null, office
        ? `${office.name} · ${countShare(office.pendingCount, office.shipments)}`
        : 'Sin oficina con saldo pendiente');
    });

    const notes = [];
    const unclassified = summary.shipments - summary.paidCount - summary.pendingCount;
    if (unclassified) notes.push(`Estado de cobro sin clasificar en ${shipmentCount(unclassified)}. Sus importes se incluyen en el total emitido.`);
    if (missingAmounts) notes.push(`Importe sin informar en ${shipmentCount(missingAmounts)}.`);
    const note = paymentPanel.querySelector('[data-payment-note]');
    note.textContent = notes.join(' ');
    note.hidden = !notes.length;

    const fragment = document.createDocumentFragment();
    ranking.forEach((office, index) => {
      const tr = node('tr');
      addText(tr, 'td', numberText(index + 1));
      addText(tr, 'th', office.name || 'Sin oficina informada').scope = 'row';
      addText(tr, 'td', numberText(office.shipments));
      addText(tr, 'td', numberText(office.paidCount));
      addText(tr, 'td', numberText(office.pendingCount));
      const share = office.pendingCount / office.shipments;
      const percent = addText(tr, 'td', percentFormat.format(share), 'enc-payment-percent');
      percent.style.setProperty('--enc-payment-share', `${share * 100}%`);
      addText(tr, 'td', paymentMoney(office.issued));
      addText(tr, 'td', paymentMoney(office.paid));
      addText(tr, 'td', paymentMoney(office.pending), office.pending > 0n ? 'enc-payment-balance' : '');
      fragment.append(tr);
    });
    paymentPanel.querySelector('[data-payment-ranking]').replaceChildren(fragment);
  };
  const bulkBar = root.querySelector('[data-bulk-bar]');
  const bulkAll = root.querySelector('[data-bulk-all]');
  const bulkPage = bulkBar.querySelector('[data-bulk-page]');
  const bulkClear = bulkBar.querySelector('[data-bulk-clear]');
  const bulkOpen = bulkBar.querySelector('[data-bulk-open]');
  // Los registros permanecen en memoria al paginar. Solo se reemplazan sus casillas.
  const canSelect = ({ row }) => trackingReady && row.tipo_origen === 'KUPOS' && Number(row.activo) === 1;
  let eligibleRecords = [];
  const selected = new Set();
  const pageChoices = new Map();
  const selectionTotal = selection => {
    let total = 0n, missing = 0;
    for (const { row } of selection) {
      const amount = paymentAmount(row.total);
      if (amount === null) missing++;
      else total += amount;
    }
    return (missing === selection.length ? 'Sin importe' : paymentMoney(total))
      + (missing && missing < selection.length ? ' · ' + missing + ' sin importe' : '');
  };
  const syncSelection = () => {
    const count = selected.size;
    const total = eligibleRecords.length;
    bulkBar.hidden = bulkAll.disabled = !total;
    bulkPage.hidden = !pageChoices.size || pageChoices.size === total;
    bulkClear.hidden = bulkOpen.disabled = !count;
    bulkAll.indeterminate = count > 0 && count < total;
    bulkAll.checked = count > 0 && count === total;
    bulkBar.querySelector('[data-bulk-count]').textContent = 'Selección de ' + numberText(count) + ' de ' + shipmentCount(total)
      + (count ? ' · ' + selectionTotal(Array.from(selected)) : '');
  };
  const markChoice = (box, checked) => {
    box.checked = checked;
    box.closest('tr').classList.toggle('is-selected', checked);
  };
  const replaceSelection = records => {
    selected.clear();
    for (const record of records) selected.add(record);
    for (const [box, record] of pageChoices) markChoice(box, selected.has(record));
    syncSelection();
  };
  bulkAll.addEventListener('change', () => replaceSelection(bulkAll.checked ? eligibleRecords : []));
  bulkPage.addEventListener('click', () => replaceSelection(pageChoices.values()));
  bulkClear.addEventListener('click', () => { replaceSelection([]); bulkAll.focus({ preventScroll: true }); });
  tableBody.addEventListener('change', event => {
    const record = pageChoices.get(event.target);
    if (!record) return;
    if (event.target.checked) selected.add(record);
    else selected.delete(record);
    markChoice(event.target, event.target.checked);
    syncSelection();
  });
  const appendRow = record => {
    const { row } = record;
    const tr = node('tr'); tr.dataset.inventoryRow = row.id;
    const choice = addText(tr, 'td', undefined, 'enc-bulk-cell');
    if (canSelect(record)) {
      const box = addText(choice, 'input');
      box.type = 'checkbox';
      box.setAttribute('aria-label', 'Seleccionar envío ' + (row.codigo_envio || row.id));
      pageChoices.set(box, record);
      markChoice(box, selected.has(record));
    }
    const cells = Array.from({ length: 8 }, () => { const td = node('td'); tr.append(td); return td; });
    addText(cells[0], 'span', row.tipo_origen, 'enc-inventory-source');
    const control = addText(cells[0], 'strong');
    const controlUrl = row.tipo_origen === 'KUPOS' && row.ultimo_lote_id ? `importaciones.php?id=${Number(row.ultimo_lote_id)}`
      : row.legacy_guia_id ? `detalle.php?id=${Number(row.legacy_guia_id)}` : '';
    if (controlUrl) addText(control, 'a', row.codigo_control || '-').href = controlUrl; else control.textContent = row.codigo_control || '-';
    addText(cells[0], 'small', valueText(row.fecha, 'fecha'));
    addText(cells[1], 'strong', row.codigo_envio || row.doc_fiscal || '-');
    addText(cells[1], 'small', row.codigo_envio ? row.doc_fiscal || 'Sin documento fiscal' : row.guia_remision || '');
    cells[2].append(document.createTextNode(row.remitente || '-')); addText(cells[2], 'small', `Para: ${row.destinatario || '-'}`);
    if (row.articulos !== null) addText(cells[2], 'small', `${row.articulos} artículo(s)`);
    cells[3].append(document.createTextNode(`${row.origen || '-'} - ${row.destino || '-'}`));
    addText(cells[3], 'small', row.oficina_destino || '-'); if (row.sucursal) addText(cells[3], 'small', `Sucursal: ${row.sucursal}`);
    if (trackingReady && row.tipo_origen === 'KUPOS') {
      const edit = addText(cells[4], 'button', undefined, 'enc-tracking-edit');
      edit.type = 'button'; edit.dataset.trackingEdit = row.id;
      edit.title = 'Editar seguimiento y pago';
      edit.setAttribute('aria-haspopup', 'dialog');
      const label = addText(edit, 'span', row.seguimiento_visible || 'Sin informar');
      if (row.seguimiento_manual) {
        edit.classList.add('is-manual');
        addText(label, 'small', 'Manual');
      }
      addText(edit, 'i', undefined, 'bi bi-pencil').setAttribute('aria-hidden', 'true');
      edit.setAttribute('aria-label', `Editar seguimiento y pago de ${row.codigo_envio}. ${row.seguimiento_visible || 'Sin informar'}. ${row.seguimiento_manual ? 'Manual' : 'Automático'}`);
    } else {
      cells[4].append(document.createTextNode(row.seguimiento_visible || '-'));
    }
    addText(cells[4], 'small', row.estatus || '');
    if (!Number(row.activo)) addText(cells[4], 'small', 'Retirado del manifiesto');
    addText(cells[5], 'small', row.tipo_origen === 'KUPOS' ? 'Total' : 'Importe cobrado');
    const amount = row.tipo_origen === 'KUPOS' ? row.total : row.importe_cobrado;
    addText(cells[5], 'strong', amount === null || amount === '' ? '-' : `S/ ${Number(amount).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 4 })}`);
    addText(cells[5], 'small', row.estado_pago_visible || '-'); addText(cells[5], 'small', row.tipo_pago_visible || '');
    if (row.estado_pago_manual) addText(cells[5], 'small', 'Pago manual', 'enc-pay-manual');
    addText(cells[6], 'span', row.revision_estado, `enc-state ${row.revision_estado === 'REZAGADO' ? 'enc-state--danger' : 'enc-state--muted'}`);
    const actions = addText(cells[7], 'div', undefined, 'enc-inventory-actions');
    [['info', 'Información', 'bi-info-circle'], ['history', 'Historial', 'bi-clock-history']].forEach(([key, label, icon]) => {
      const button = addText(actions, 'button', undefined, 'stock-btn stock-btn--soft stock-btn--sm'); button.type = 'button'; button.setAttribute(`data-inventory-${key}`, row.id);
      const i = addText(button, 'i', undefined, `bi ${icon}`); i.setAttribute('aria-hidden', 'true'); button.append(document.createTextNode(` ${label}`));
    });
    if (row.legacy_documento_id) addText(actions, 'a', 'Revisar PDF', 'stock-btn stock-btn--soft stock-btn--sm').href = `revision_manifiesto.php?documento=${Number(row.legacy_documento_id)}`;
    return tr;
  };
  const renderPagers = () => {
    const pages = Math.max(1, Math.ceil(filtered.length / pageSize));
    pagers.forEach((pager, index) => {
      pager.replaceChildren();
      const first = filtered.length ? (page - 1) * pageSize + 1 : 0;
      addText(pager, 'p', `${numberText(first)}–${numberText(Math.min(page * pageSize, filtered.length))} de ${numberText(filtered.length)} envíos`, 'enc-pager__count');
      const nav = addText(pager, 'nav'); nav.setAttribute('aria-label', index ? 'Páginas inferiores del inventario' : 'Páginas del inventario');
      const button = (label, target, disabled, current = false) => {
        const b = addText(nav, 'button', label); b.type = 'button'; b.disabled = disabled;
        if (current) b.setAttribute('aria-current', 'page');
        b.setAttribute('aria-label', /^\d+$/.test(label) ? `Ir a página ${target}` : label);
        b.addEventListener('click', () => { page = target; renderPage(); pagers[index].querySelector('[aria-current=page]')?.focus({ preventScroll: true }); });
      };
      button('Anterior', page - 1, page === 1);
      const numbers = [...new Set([1, pages, page - 1, page, page + 1])].filter(n => n >= 1 && n <= pages).sort((a, b) => a - b);
      let last = 0; numbers.forEach(n => { if (last && n > last + 1) addText(nav, 'span', '…'); button(String(n), n, n === page, n === page); last = n; });
      button('Siguiente', page + 1, page === pages);
      if (pages > 1) {
        const jump = addText(pager, 'form', undefined, 'enc-pager__jump'); const label = addText(jump, 'label', 'Ir a página ');
        const input = addText(label, 'input'); input.type = 'number'; input.min = '1'; input.max = String(pages); input.value = page; input.required = true; input.setAttribute('aria-label', 'Número de página');
        const go = addText(jump, 'button', 'Ir', 'stock-btn stock-btn--soft stock-btn--sm'); go.type = 'submit';
        jump.addEventListener('submit', event => { event.preventDefault(); page = Math.min(pages, Math.max(1, Number(input.value) || 1)); renderPage(); });
      }
    });
  };
  const renderPage = (values = currentFilters()) => {
    page = Math.min(page, Math.max(1, Math.ceil(filtered.length / pageSize)));
    const fragment = document.createDocumentFragment();
    pageChoices.clear();
    filtered.slice((page - 1) * pageSize, page * pageSize).forEach(record => fragment.append(appendRow(record)));
    tableBody.closest('table').classList.toggle('has-bulk', eligibleRecords.length > 0);
    syncSelection();
    if (!filtered.length) { const tr = node('tr'); const td = addText(tr, 'td', config.load_error ? 'La búsqueda no pudo completarse. Vuelve a buscar.' : records.length ? 'No hay encomiendas para estos filtros. Puedes limpiarlos sin repetir la búsqueda.' : 'No hay encomiendas para esta búsqueda.', 'enc-inventory-empty'); td.colSpan = 9; fragment.append(tr); }
    tableBody.replaceChildren(fragment); excelButton.disabled = !filtered.length;
    exportStatus.textContent = ''; trackingStatus.textContent = ''; renderPagers(); syncLocation(values);
  };
  const render = () => {
    const values = currentFilters();
    const words = normalize(values.texto_pantalla).split(/\s+/).filter(Boolean);
    filtered = records.filter(record => {
      const row = record.row;
      if (!filterForm.elements.archivados.checked && !Number(row.activo)) return false;
      if (values.tipo_envio && record.modality !== values.tipo_envio) return false;
      if (values.revision && row.revision_estado !== values.revision) return false;
      if (!words.every(word => record.screenText.includes(word))) return false;
      if (!Object.keys(multiFields).every(field => !values[field].length || values[field].some(value => value === missing ? row[field] === null || row[field] === '' : String(row[field]) === value))) return false;
      return Object.entries(fieldMap).every(([filter, field]) => !values[filter] || (values[filter] === missing ? row[field] === null || row[field] === '' : String(row[field]) === values[filter]));
    });
    // Cambiar filtros o guardar inicia una selección nueva. Paginar solo ejecuta renderPage.
    selected.clear();
    eligibleRecords = filtered.filter(canSelect);
    const counts = { total: filtered.length, articulos: 0, rezagados: 0, kupos: 0 };
    filtered.forEach(({ row }) => { counts.articulos += Number(row.articulos) || 0; counts.rezagados += Number(row.revision_estado === 'REZAGADO'); counts.kupos += Number(row.tipo_origen === 'KUPOS'); });
    Object.entries(counts).forEach(([key, value]) => { root.querySelector(`[data-inventory-kpi=${key}]`).textContent = numberText(value); });
    root.querySelector('[data-inventory-count]').textContent = `${numberText(filtered.length)} de ${numberText(records.length)} envíos cargados`;
    const active = Object.values(values).filter(value => Array.isArray(value) ? value.length > 0 : !!value).length + Number(filterForm.elements.archivados.checked);
    root.querySelector('[data-inventory-filter-count]').textContent = active ? `${active} ${active === 1 ? 'filtro aplicado' : 'filtros aplicados'}` : 'Todos los resultados cargados';
    renderPaymentSummary(filtered);
    renderPage(values);
  };
  filterForm.addEventListener('submit', event => event.preventDefault());
  filterForm.addEventListener('change', event => { if (!event.target.closest('[data-inventory-multi]')) applyLocalFilters(); });
  screenInput.addEventListener('input', applyLocalFilters);
  root.querySelector('[data-inventory-clear-filters]').addEventListener('click', () => { filterFields.forEach(field => { filterForm.elements[field].value = ''; }); multiPickers.forEach(picker => picker.clear(false)); closeMultiPickers(); screenInput.value = ''; filterForm.elements.archivados.checked = false; page = 1; render(); });
  excelButton.addEventListener('click', () => {
    if (!filtered.length) return;
    try {
      if (!window.XLSX?.utils) throw new Error('No se cargó el generador de Excel. Actualiza la página e intenta nuevamente.');
      const headers = { id: 'ID inventario', codigo_control: 'Control encomienda', ...labels, sedes_vinculadas: 'Sedes vinculadas Norte360',
        seguimiento_kupos: 'Seguimiento Kupos', modo_seguimiento: 'Modo de seguimiento',
        estado_pago_kupos: 'Estado de pago Kupos', tipo_pago_kupos: 'Tipo de pago Kupos', modo_pago: 'Modo de pago' };
      const keys = Object.keys(headers);
      const numeric = new Set(['articulos', 'total', 'importe_cobrado', 'peso']);
      const data = filtered.map(({ row, sedeIds }) => keys.map(key => {
        if (key === 'sedes_vinculadas') return sedeIds.map(id => sedeNames.get(id) || `Sede ${id}`).join(' / ');
        if (key === 'seguimiento') return row.seguimiento_visible ?? '';
        if (key === 'seguimiento_kupos') return row.seguimiento ?? '';
        if (key === 'modo_seguimiento') return row.tipo_origen === 'KUPOS' ? (row.seguimiento_manual ? 'Manual' : 'Automático') : '';
        if (key === 'estado_pago') return row.estado_pago_visible ?? '';
        if (key === 'tipo_pago') return row.tipo_pago_visible ?? '';
        if (key === 'estado_pago_kupos') return row.tipo_origen === 'KUPOS' ? row.estado_pago ?? '' : '';
        if (key === 'tipo_pago_kupos') return row.tipo_origen === 'KUPOS' ? row.tipo_pago ?? '' : '';
        if (key === 'modo_pago') return row.tipo_origen === 'KUPOS' ? (row.estado_pago_manual ? 'Manual' : 'Automático') : '';
        const value = row[key]; if (value === null || value === undefined || value === '') return '';
        if (key === 'activo') return Number(value) ? 'Sí' : 'No';
        // Excel conserva 15 cifras numéricas: los importes mayores se mantienen como texto exacto.
        if (numeric.has(key) && Number.isFinite(Number(value)) && String(value).replace(/[^0-9]/g, '').length <= 15) return Number(value);
        return String(value);
      }));
      const sheet = XLSX.utils.aoa_to_sheet([Object.values(headers), ...data]);
      sheet['!cols'] = keys.map(key => ({ wch: ['remitente', 'destinatario', 'revision_observacion', 'sedes_vinculadas'].includes(key) ? 35 : 22 }));
      sheet['!autofilter'] = { ref: XLSX.utils.encode_range({ s: { r: 0, c: 0 }, e: { r: data.length, c: keys.length - 1 } }) };
      keys.forEach((key, column) => { if (!['total', 'importe_cobrado', 'peso'].includes(key)) return; for (let r = 1; r <= data.length; r++) { const cell = sheet[XLSX.utils.encode_cell({ r, c: column })]; if (cell?.t === 'n') cell.z = '#,##0.0000'; } });
      const query = [['Consulta', 'Valor'], ['Origen del registro', config.search.origen_registro || 'Todos'], ['Buscar', config.search.buscar || ''], ['Fecha del envío desde', config.search.desde || ''], ['Fecha del envío hasta', config.search.hasta || ''], ['Control seleccionado (ID)', config.search.lote || ''], ['Envíos exportados', filtered.length], ['Resultados cargados', records.length]];
      filterFields.forEach(field => { const select = filterForm.elements[field]; query.push([select.closest('label').querySelector('span').textContent, select.selectedOptions[0]?.textContent || 'Todos']); });
      multiPickers.forEach((picker, field) => query.push([multiFields[field], picker.text()]));
      query.push(['Texto en pantalla', screenInput.value.trim()]);
      query.push(['Incluir retirados de manifiestos', filterForm.elements.archivados.checked ? 'Sí' : 'No']);
      const workbook = XLSX.utils.book_new(); XLSX.utils.book_append_sheet(workbook, sheet, 'Encomiendas');
      const querySheet = XLSX.utils.aoa_to_sheet(query); querySheet['!cols'] = [{ wch: 36 }, { wch: 70 }]; XLSX.utils.book_append_sheet(workbook, querySheet, 'Consulta');
      const date = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Lima', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
      XLSX.writeFile(workbook, `Inventario_Encomiendas_${date}.xlsx`, { compression: true });
      exportStatus.textContent = `${numberText(filtered.length)} envíos exportados, incluidas todas las páginas.`;
    } catch (error) { exportStatus.textContent = error.message || 'No se pudo generar el Excel.'; }
  });
  render();
  const editor = root.querySelector('[data-tracking-editor]');
  const trackingForm = editor.querySelector('form');
  const trackingSelect = trackingForm.elements.seguimiento_manual;
  const previousTracking = editor.querySelector('[data-tracking-previous]');
  const resetTracking = editor.querySelector('[data-tracking-reset]');
  const trackingError = editor.querySelector('[data-tracking-error]');
  const paymentSection = editor.querySelector('[data-edit-payment]');
  const paymentUnavailable = editor.querySelector('[data-payment-unavailable]');
  const paymentHelp = editor.querySelector('#encPaymentHelp');
  const stateSelect = trackingForm.elements.estado_pago_manual;
  const methodSelect = trackingForm.elements.tipo_pago_manual;
  const resetPayment = editor.querySelector('[data-pay-reset]');
  let editingRecord;
  let savingTracking = false;
  let trackingManual, paymentManual, paymentOptions;
  const showMode = (label, button, manual, field) => {
    label.textContent = manual ? 'Manual' : 'Kupos';
    label.classList.toggle('is-manual', manual);
    button.textContent = manual ? 'Restablecer automático' : 'Fijar valor actual';
    button.setAttribute('aria-label', manual ? `Restablecer ${field} automático de Kupos` : `Fijar valor actual de ${field}`);
  };
  const refreshEditor = () => {
    showMode(editor.querySelector('[data-tracking-mode]'), resetTracking, trackingManual, 'seguimiento');
    resetTracking.disabled = !trackingManual && !trackingSelect.value;
    previousTracking.hidden = !trackingManual || !!trackingSelect.value;
    trackingSelect.required = trackingManual && previousTracking.hidden;
    if (!paymentOptions) return;
    showMode(editor.querySelector('[data-pay-mode]'), resetPayment, paymentManual, 'pago');
    resetPayment.disabled = !paymentManual && !stateSelect.value;
    stateSelect.required = paymentManual;
    methodSelect.required = paymentManual;
    const pending = stateSelect.value === 'Cobro a Destino';
    const deliveredPending = pending && trackingSelect.value === 'Entregado';
    paymentHelp.classList.toggle('is-pending', deliveredPending);
    paymentHelp.textContent = deliveredPending
      ? 'El envío quedará entregado con cobro pendiente. Si ya cobraste, elige Cobrado y el tipo de pago.'
      : pending ? 'El importe se contará como pendiente de cobro.'
      : !stateSelect.value ? 'Elige el estado de pago según la modalidad del envío.'
      : paymentManual && !methodSelect.value ? 'Selecciona el medio que usaste para cobrar.'
      : 'El importe se contará como cobrado.';
  };
  const setTracking = value => {
    trackingSelect.value = value ?? '';
    if (trackingSelect.selectedIndex < 0) trackingSelect.value = '';
  };
  const setOptions = (select, choices, value, placeholder) => {
    select.replaceChildren();
    if (!choices.includes(value)) {
      selectOption(select, '', value || placeholder);
      select.options[0].disabled = true;
    }
    choices.forEach(choice => selectOption(select, choice, choice));
    select.value = choices.includes(value) ? value : '';
  };
  const setMethods = value => {
    const choices = paymentOptions[stateSelect.value] || [];
    setOptions(methodSelect, choices, value, 'Selecciona un medio');
    methodSelect.disabled = choices.length < 2;
  };
  const setPayment = (state, method) => {
    setOptions(stateSelect, Object.keys(paymentOptions), state, 'Selecciona un estado');
    setMethods(method);
  };
  trackingSelect.addEventListener('change', () => { trackingManual = true; refreshEditor(); });
  resetTracking.addEventListener('click', () => {
    trackingManual = !trackingManual;
    if (!trackingManual) setTracking(editingRecord.row.seguimiento);
    refreshEditor();
  });
  stateSelect.addEventListener('change', () => {
    paymentManual = true;
    const methods = paymentOptions[stateSelect.value];
    // Un cobro nuevo exige elegir el medio real. Solo el pago pendiente tiene un tipo único.
    setMethods(methods.length === 1 ? methods[0] : '');
    refreshEditor();
  });
  methodSelect.addEventListener('change', () => { paymentManual = true; refreshEditor(); });
  resetPayment.addEventListener('click', () => {
    paymentManual = !paymentManual;
    if (!paymentManual) setPayment(editingRecord.row.estado_pago, editingRecord.row.tipo_pago);
    else if (paymentOptions[stateSelect.value].length === 1) setMethods(paymentOptions[stateSelect.value][0]);
    refreshEditor();
  });
  tableBody.addEventListener('click', event => {
    const button = event.target.closest('[data-tracking-edit]');
    if (!button || savingTracking) return;
    editingRecord = records.find(record => record.row === rows[button.dataset.trackingEdit]);
    const row = editingRecord.row;
    const modality = editingRecord.modality;
    const modeName = { CE: 'Contra entrega', CP: 'Pagado al enviar' }[modality];
    editor.querySelector('[data-tracking-code]').textContent = [row.codigo_envio, modeName, valueText(row.total, 'total')].filter(Boolean).join(' · ');
    editor.querySelector('[data-tracking-original]').textContent = [row.seguimiento, row.estado_pago, row.tipo_pago].map(value => value || 'Sin informar').join(' · ');
    trackingManual = !!row.seguimiento_manual;
    setTracking(row.seguimiento_visible);
    previousTracking.textContent = `Estado manual actual: ${row.seguimiento_manual || ''}`;
    const paymentReady = 'estado_pago_manual' in row && 'tipo_pago_manual' in row;
    paymentOptions = paymentReady && config.payment_options[modality];
    paymentSection.hidden = !paymentOptions;
    paymentUnavailable.hidden = !!paymentOptions;
    paymentUnavailable.textContent = paymentReady ? 'El pago manual solo está disponible para envíos CE y CP.' : 'La edición de pagos está pendiente de instalación.';
    paymentManual = !!row.estado_pago_manual;
    stateSelect.disabled = !paymentOptions;
    methodSelect.disabled = !paymentOptions;
    if (paymentOptions) setPayment(row.estado_pago_visible, row.tipo_pago_visible);
    refreshEditor();
    trackingError.textContent = ''; trackingStatus.textContent = '';
    editor.showModal();
  });
  editor.querySelector('[data-tracking-cancel]').addEventListener('click', () => editor.close());
  editor.addEventListener('cancel', event => { if (savingTracking) event.preventDefault(); });
  const applyManualResult = (record, result) => {
    for (const key of ['seguimiento_manual', 'estado_pago_manual', 'tipo_pago_manual', 'version']) {
      if (key in result) record.row[key] = result[key];
    }
    const id = Number(record.row.id);
    historyCache.delete(id); historyRequests.delete(id);
    indexRecord(record);
  };
  const renderAfterEdit = () => {
    for (const key of ['seguimiento', 'pago', 'tipo_pago']) fillOptions(key, fieldMap[key]);
    render();
  };
  const saveTracking = async () => {
    if (savingTracking) return;
    const row = editingRecord.row;
    const data = new FormData();
    data.set('id', row.id); data.set('version', row.version); data.set('csrf_token', root.dataset.csrf);
    data.set('accion', 'editar_envio');
    const keepTracking = trackingManual ? !trackingSelect.value || trackingSelect.value === row.seguimiento_manual : !row.seguimiento_manual;
    const keepPayment = !paymentOptions || (paymentManual
      ? stateSelect.value === row.estado_pago_manual && methodSelect.value === row.tipo_pago_manual
      : !row.estado_pago_manual);
    data.set('modo_seguimiento', keepTracking ? 'conservar' : trackingManual ? 'manual' : 'kupos');
    if (trackingManual) data.set('seguimiento_manual', trackingSelect.value);
    data.set('modo_pago', keepPayment ? 'conservar' : paymentManual ? 'manual' : 'kupos');
    if (paymentOptions && paymentManual) {
      data.set('estado_pago_manual', stateSelect.value);
      data.set('tipo_pago_manual', methodSelect.value);
    }
    savingTracking = true;
    trackingError.textContent = '';
    const enabled = Array.from(trackingForm.elements).filter(control => !control.disabled);
    for (const control of enabled) control.disabled = true;
    try {
      const response = await fetch('actions/inventario.php', { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' } });
      const result = await response.json();
      if (!result.ok) { trackingError.textContent = result.message || 'No se pudieron guardar los cambios.'; return; }
      applyManualResult(editingRecord, result);
      renderAfterEdit();
      editor.close();
      const updated = tableBody.querySelector(`[data-tracking-edit="${row.id}"]`);
      trackingStatus.textContent = `${row.codigo_envio} · ${result.message}${updated ? '' : ' El envío ya no coincide con los filtros.'}`;
      (updated || tableBody.closest('.enc-inventory-table-wrap')).focus({ preventScroll: true });
    } catch (error) {
      trackingError.textContent = 'No se pudo confirmar el guardado. Actualiza la página para verificar los cambios.';
    } finally {
      savingTracking = false;
      for (const control of enabled) control.disabled = false;
    }
  };
  trackingForm.addEventListener('submit', event => { event.preventDefault(); saveTracking(); });

  const bulkEditor = root.querySelector('[data-bulk-editor]');
  const bulkForm = bulkEditor.querySelector('form');
  const bulkTracking = bulkForm.elements.seguimiento_manual;
  const bulkConfirm = bulkForm.elements.confirmar;
  const bulkSave = bulkForm.querySelector('[type=submit]');
  const bulkError = bulkForm.querySelector('[data-bulk-error]');
  const bulkPayments = Array.from(bulkForm.querySelectorAll('[data-bulk-payment]'), section => ({
    section, code: section.dataset.bulkPayment, state: section.querySelector('[data-bulk-state]'),
    method: section.querySelector('[data-bulk-method]'),
  }));
  let bulkSelection = [];
  let savingBulk = false;
  const setBulkMethods = ({ code, state, method }) => {
    const choices = config.payment_options[code][state.value] || [];
    setOptions(method, choices, choices.length === 1 ? choices[0] : '',
      !state.value ? 'Sin cambios' : state.value === 'kupos' ? 'Según Kupos' : 'Selecciona un medio');
    method.required = choices.length > 1;
    method.disabled = !method.required;
  };
  const refreshBulk = () => {
    const payments = bulkPayments.filter(group => !group.section.hidden && group.state.value);
    const targets = bulkTracking.value ? bulkSelection
      : bulkSelection.filter(record => payments.some(group => group.code === record.modality));
    const incomplete = payments.some(({ method }) => method.required && !method.value);
    bulkConfirm.disabled = !targets.length || incomplete;
    bulkForm.querySelector('[data-bulk-confirm]').textContent = !targets.length ? 'Elige al menos un cambio.'
      : incomplete ? 'Selecciona el tipo de pago para confirmar.'
      : 'Confirmo los cambios para ' + shipmentCount(targets.length) + ' · ' + selectionTotal(targets);
    bulkSave.disabled = bulkConfirm.disabled || !bulkConfirm.checked;
  };
  bulkForm.addEventListener('change', event => {
    if (event.target !== bulkConfirm) bulkConfirm.checked = false;
    const group = bulkPayments.find(item => item.state === event.target);
    if (group) setBulkMethods(group);
    refreshBulk();
  });
  bulkOpen.addEventListener('click', () => {
    if (savingBulk) return;
    bulkSelection = Array.from(selected);
    if (!bulkSelection.length) return;
    bulkForm.reset();
    bulkError.textContent = trackingStatus.textContent = '';
    bulkForm.querySelector('#encBulkSummary').textContent = 'Selección de ' + shipmentCount(bulkSelection.length)
      + ' · ' + selectionTotal(bulkSelection);
    const outside = bulkSelection.length - Array.from(pageChoices.values()).filter(record => selected.has(record)).length;
    const otherPages = bulkForm.querySelector('[data-bulk-other-pages]');
    otherPages.hidden = !outside;
    otherPages.textContent = 'La selección incluye ' + shipmentCount(outside) + ' de otras páginas.';
    const paymentReady = bulkSelection.every(({ row }) => 'estado_pago_manual' in row && 'tipo_pago_manual' in row);
    for (const group of bulkPayments) {
      const matches = bulkSelection.filter(record => record.modality === group.code);
      group.section.hidden = !paymentReady || !matches.length;
      setBulkMethods(group);
      if (!group.section.hidden) group.section.querySelector('[data-bulk-subtotal]').textContent =
        shipmentCount(matches.length) + ' · ' + selectionTotal(matches);
    }
    const others = bulkSelection.filter(record => record.modality === 'OTRO').length;
    const unavailable = bulkForm.querySelector('[data-bulk-unavailable]');
    unavailable.hidden = paymentReady && !others;
    unavailable.textContent = paymentReady ? 'Solo puedes cambiar el seguimiento de ' + shipmentCount(others) + ' sin código CE o CP.'
      : 'La edición de pagos está pendiente de instalación.';
    refreshBulk();
    bulkEditor.showModal();
  });
  bulkForm.querySelector('[data-bulk-cancel]').addEventListener('click', () => bulkEditor.close());
  bulkEditor.addEventListener('cancel', event => { if (savingBulk) event.preventDefault(); });
  bulkForm.addEventListener('submit', async event => {
    event.preventDefault();
    if (savingBulk || bulkSave.disabled || !bulkConfirm.checked || !bulkSelection.length) return;
    const data = new FormData();
    data.set('csrf_token', root.dataset.csrf);
    data.set('accion', 'editar_seleccion');
    data.set('seleccion', JSON.stringify(bulkSelection.map(({ row }) => ({ id: Number(row.id), version: Number(row.version) }))));
    data.set('modo_seguimiento', !bulkTracking.value ? 'conservar' : bulkTracking.value === 'kupos' ? 'kupos' : 'manual');
    if (data.get('modo_seguimiento') === 'manual') data.set('seguimiento_manual', bulkTracking.value);
    for (const { code, section, state, method } of bulkPayments) {
      if (section.hidden || !state.value) continue;
      const key = 'pagos[' + code + ']';
      data.set(key + '[modo_pago]', state.value === 'kupos' ? 'kupos' : 'manual');
      if (state.value !== 'kupos') {
        data.set(key + '[estado_pago_manual]', state.value);
        data.set(key + '[tipo_pago_manual]', method.value);
      }
    }
    savingBulk = true;
    bulkError.textContent = '';
    bulkSave.textContent = 'Guardando…';
    const enabled = Array.from(bulkForm.elements).filter(control => !control.disabled);
    for (const control of enabled) control.disabled = true;
    try {
      const response = await fetch('actions/inventario.php', { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' } });
      const result = await response.json();
      if (!result.ok) { bulkError.textContent = result.message || 'No se pudo guardar la selección.'; return; }
      const updates = new Map(result.actualizados.map(update => [Number(update.id), update]));
      for (const record of bulkSelection) {
        const update = updates.get(Number(record.row.id));
        if (update) applyManualResult(record, update);
      }
      renderAfterEdit();
      bulkEditor.close();
      const unchanged = bulkSelection.length - updates.size;
      trackingStatus.textContent = (updates.size === 1 ? 'Se actualizó ' : 'Se actualizaron ') + shipmentCount(updates.size)
        + (unchanged ? ' y ' + shipmentCount(unchanged) + (unchanged === 1 ? ' quedó' : ' quedaron') + ' sin cambios.' : '.');
      trackingStatus.scrollIntoView({ block: 'center' });
    } catch (error) {
      bulkError.textContent = 'No se pudo confirmar el guardado. Actualiza la página para verificar los cambios.';
    } finally {
      savingBulk = false;
      bulkSave.textContent = 'Guardar selección';
      for (const control of enabled) control.disabled = false;
      if (bulkError.textContent) { bulkConfirm.checked = false; refreshBulk(); }
    }
  });
  const rememberHistoryView = () => {
    if (activeId && activeMode === 'history' && body.querySelector('[data-history-event]')) expandedHistory.set(activeId, new Set(Array.from(body.querySelectorAll('[data-history-event][open]')).map(details => details.dataset.historyEvent)));
  };
  const show = (id, heading, mode = 'info') => {
    rememberHistoryView();
    activeId = id;
    activeMode = mode;
    title.textContent = heading;
    const row = rows[id] || {};
    element.querySelector('[data-inventory-modal-kicker]').textContent = mode === 'history' ? 'Historial de encomienda' : 'Información de encomienda';
    element.querySelector('[data-inventory-modal-subtitle]').textContent = [row.tipo_origen, row.codigo_control, row.fecha ? valueText(row.fecha, 'fecha') : ''].filter(Boolean).join(' | ');
    element.querySelectorAll('[data-inventory-mode]').forEach(button => { const selected = button.dataset.inventoryMode === mode; button.classList.toggle('is-active', selected); button.setAttribute('aria-pressed', String(selected)); });
    body.scrollTop = 0;
    if (window.bootstrap?.Modal) bootstrap.Modal.getOrCreateInstance(element).show();
  };
  const hasValue = value => value !== null && value !== undefined && value !== '';
  const reviewLabel = state => ({ PENDIENTE: 'Pendiente', OK: 'Revisado', REZAGADO: 'Rezagado', OBSERVADO: 'Observado' }[state] || state || 'Sin revisión');
  const disclosure = (text, cls = '') => {
    const details = node('details', undefined, `enc-info-disclosure ${cls}`);
    const summary = addText(details, 'summary', text); addText(summary, 'i', undefined, 'bi bi-chevron-down').setAttribute('aria-hidden', 'true');
    return details;
  };
  const information = id => {
    const row = rows[id];
    if (!row) return;
    show(id, row.codigo_envio || row.doc_fiscal || `Encomienda ${id}`);
    body.replaceChildren();
    const used = new Set(['codigo_envio', 'fecha', 'tipo_origen', 'revision_estado']);
    const badges = node('div', undefined, 'enc-shipment-badges');
    if (row.seguimiento_manual) {
      addText(badges, 'span', `Manual · ${row.seguimiento_manual}`, 'enc-shipment-badge enc-shipment-badge--manual');
      addText(badges, 'span', `Kupos · ${row.seguimiento || 'Sin informar'}`, 'enc-shipment-badge');
    } else if (hasValue(row.seguimiento)) addText(badges, 'span', row.seguimiento, 'enc-shipment-badge');
    used.add('seguimiento');
    if (hasValue(row.estatus)) { addText(badges, 'span', `Estado: ${row.estatus}`, 'enc-shipment-badge enc-shipment-badge--review'); used.add('estatus'); }
    addText(badges, 'span', `Revisión: ${reviewLabel(row.revision_estado)}`, 'enc-shipment-badge enc-shipment-badge--review');
    if (!Number(row.activo)) addText(badges, 'span', 'Retirado del manifiesto', 'enc-shipment-badge enc-shipment-badge--warning');
    body.append(badges);
    const people = node('dl', undefined, 'enc-shipment-people');
    [['remitente', 'Remitente'], ['destinatario', 'Destinatario']].forEach(([field, label]) => {
      const entry = addText(people, 'div'); entry.append(node('dt', label), node('dd', row[field] || 'No informado')); used.add(field);
    });
    body.append(people);
    const route = node('div', undefined, 'enc-shipment-route');
    const origin = addText(route, 'div'); addText(origin, 'small', 'Origen'); addText(origin, 'strong', row.origen || 'No informado');
    if (hasValue(row.sucursal)) addText(origin, 'span', row.sucursal);
    addText(route, 'i', undefined, 'bi bi-arrow-right').setAttribute('aria-hidden', 'true');
    const destination = addText(route, 'div'); addText(destination, 'small', 'Destino'); addText(destination, 'strong', row.destino || 'No informado');
    if (hasValue(row.oficina_destino)) addText(destination, 'span', row.oficina_destino);
    ['origen', 'destino', 'sucursal', 'oficina_destino'].forEach(field => used.add(field)); body.append(route);
    const facts = node('dl', undefined, 'enc-shipment-facts');
    const fact = (label, value, secondary) => {
      const entry = addText(facts, 'div'); entry.append(node('dt', label), node('dd', value));
      if (hasValue(secondary)) addText(entry, 'small', secondary);
    };
    fact('Artículos', hasValue(row.articulos) ? String(row.articulos) : 'No informado'); used.add('articulos');
    const amount = row.tipo_origen === 'KUPOS' ? 'total' : 'importe_cobrado';
    fact(amount === 'total' ? 'Total' : 'Importe cobrado', hasValue(row[amount]) ? valueText(row[amount], amount) : 'No informado'); used.add(amount);
    fact(row.estado_pago_manual ? 'Pago manual' : 'Pago', row.estado_pago_visible || row.tipo_pago_visible || 'No informado', row.estado_pago_visible ? row.tipo_pago_visible : '');
    used.add('estado_pago'); used.add('tipo_pago');
    if (row.estado_pago_manual) fact('Pago de Kupos', row.estado_pago || 'Sin informar', row.tipo_pago);
    fact('Documento', row.doc_fiscal || 'Sin documento fiscal', row.documento_fiscal); used.add('doc_fiscal'); used.add('documento_fiscal');
    body.append(facts);
    if (hasValue(row.revision_observacion)) {
      const note = node('section', undefined, 'enc-shipment-note'); note.append(node('strong', 'Observación Norte360'), node('p', row.revision_observacion)); body.append(note); used.add('revision_observacion');
    }
    const extra = Object.entries(labels).filter(([field]) => !used.has(field) && hasValue(row[field]));
    if (extra.length) {
      const more = disclosure('Más datos'); const grid = addText(more, 'dl', undefined, 'enc-shipment-extra');
      extra.forEach(([field, label]) => { const entry = addText(grid, 'div'); entry.append(node('dt', label), node('dd', valueText(row[field], field))); });
      body.append(more);
    }
    if (row.tipo_origen === 'KUPOS') {
      const review = disclosure('Revisar encomienda', 'enc-shipment-review');
      const form = node('form', undefined, 'enc-review-local');
      const stateLabel = node('label', undefined, 'stock-field');
      stateLabel.append(node('span', 'Revisión Norte360'));
      const select = node('select'); select.name = 'estado';
      ['PENDIENTE', 'OK', 'REZAGADO', 'OBSERVADO'].forEach(state => {
        const option = node('option', reviewLabel(state)); option.value = state; option.selected = row.revision_estado === state; select.append(option);
      });
      stateLabel.append(select);
      const observationLabel = node('label', undefined, 'stock-field');
      observationLabel.append(node('span', 'Observación Norte360'));
      const observation = node('textarea'); observation.name = 'observacion'; observation.maxLength = 2000; observation.rows = 3;
      const draft = reviewDrafts.get(id);
      if (draft) select.value = draft.estado;
      observation.value = draft ? draft.observacion : row.revision_observacion || ''; observationLabel.append(observation);
      const save = node('button', 'Guardar revisión', 'stock-btn stock-btn--primary'); save.type = 'submit';
      const status = node('p'); status.setAttribute('role', 'status');
      if (draft) { status.textContent = 'Hay cambios sin guardar.'; review.open = true; }
      form.append(stateLabel, observationLabel, save, status);
      const rememberDraft = () => {
        const changed = select.value !== row.revision_estado || observation.value !== (row.revision_observacion || '');
        if (changed) reviewDrafts.set(id, { estado: select.value, observacion: observation.value }); else reviewDrafts.delete(id);
        status.textContent = changed ? 'Hay cambios sin guardar.' : '';
      };
      form.addEventListener('input', rememberDraft); form.addEventListener('change', rememberDraft);
      form.addEventListener('submit', async event => {
        event.preventDefault(); save.disabled = true;
        const data = new FormData(form);
        data.append('id', id); data.append('version', row.version); data.append('csrf_token', root.dataset.csrf);
        try {
          const response = await fetch('actions/inventario.php', { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' } });
          const result = await response.json();
          if (!result.ok) throw new Error(result.message || 'No se pudo guardar.');
          window.location.reload();
        } catch (error) { status.textContent = error.message; save.disabled = false; }
      });
      review.append(form); body.append(review);
    }
  };
  const renderHistory = result => {
    const expanded = body.querySelector('[data-history-event]') ? new Set(Array.from(body.querySelectorAll('[data-history-event][open]')).map(detail => detail.dataset.historyEvent)) : expandedHistory.get(activeId) || new Set();
    expandedHistory.set(activeId, expanded);
    body.replaceChildren();
    if (!result.historial.length) { body.append(node('p', 'Todavía no hay cambios registrados para esta encomienda.', 'enc-history-empty')); return; }
    addText(body, 'p', `${result.historial.length} ${result.historial.length === 1 ? 'evento' : 'eventos'}${result.hay_mas ? ' cargados' : ''}`, 'enc-history-count');
    const names = { ALTA: 'Encomienda registrada', INCORPORACION: 'Registro incorporado', CAMBIO: 'Datos actualizados', REVISION: 'Revisión actualizada', ARCHIVADO: 'Retirada del manifiesto', PDF_REEMPLAZADO: 'Manifiesto reemplazado',
      SEGUIMIENTO_MANUAL: 'Seguimiento manual guardado', SEGUIMIENTO_AUTOMATICO: 'Seguimiento automático restablecido',
      PAGO_MANUAL: 'Pago manual guardado', PAGO_AUTOMATICO: 'Pago automático restablecido', SEGUIMIENTO_PAGO: 'Seguimiento y pago actualizados',
      EDICION_MASIVA: 'Edición masiva de encomiendas' };
    const historyLabels = { ...labels, seguimiento: 'Seguimiento Kupos', seguimiento_manual: 'Seguimiento visible',
      estado_pago_manual: 'Estado de pago visible', tipo_pago_manual: 'Tipo de pago visible' };
    if (result.row.tipo_origen === 'KUPOS') {
      historyLabels.estado_pago = 'Estado de pago Kupos'; historyLabels.tipo_pago = 'Tipo de pago Kupos';
    }
    result.historial.forEach(event => {
      const entry = node('article', undefined, 'enc-history-event');
      const heading = addText(entry, 'header'); addText(heading, 'strong', names[event.accion] || String(event.accion || 'Evento').replaceAll('_', ' '));
      const date = String(event.fecha || '').replace(/^(\d{4})-(\d{2})-(\d{2})/, '$3/$2/$1'); const time = addText(heading, 'time', date); time.dateTime = String(event.fecha || '').replace(' ', 'T');
      addText(entry, 'p', [event.usuario || 'Usuario', event.codigo_control].filter(Boolean).join(' | '), 'enc-history-meta');
      const changes = Object.entries(event.cambios || {}).filter(([field]) => historyLabels[field]);
      const labelFor = field => field === 'total' && event.importe_heredado ? 'Importe cobrado del manifiesto' : historyLabels[field];
      const initial = ['ALTA', 'INCORPORACION'].includes(event.accion);
      addText(entry, 'p', initial ? 'Datos iniciales de la encomienda.' : changes.length ? `Cambios en ${changes.slice(0, 3).map(([field]) => labelFor(field)).join(', ')}${changes.length > 3 ? ` y ${changes.length - 3} más` : ''}.` : 'Evento conservado en el historial.', 'enc-history-description');
      if (changes.length) {
        const details = disclosure(`${initial ? 'Ver datos registrados' : 'Ver cambios'} (${changes.length})`, 'enc-history-details'); details.dataset.historyEvent = event.id;
        const buildDetails = () => {
          if (details.dataset.rendered) return;
          details.dataset.rendered = '1';
          const table = addText(details, 'table', undefined, `enc-history-table${initial ? ' is-initial' : ''}`);
          const head = addText(addText(table, 'thead'), 'tr');
          (initial ? ['Dato', 'Valor registrado'] : ['Dato', 'Antes', 'Después']).forEach(label => { addText(head, 'th', label).scope = 'col'; });
          const tbody = addText(table, 'tbody');
          changes.forEach(([field, change]) => {
            const display = value => {
              if (!field.endsWith('_manual')) return valueText(value, field);
              const original = event[field.replace(/_manual$/, '_kupos')];
              return value == null ? `${original || 'Sin informar'} (Kupos)` : `${value} (manual)`;
            };
            const tr = addText(tbody, 'tr');
            addText(tr, 'th', labelFor(field)).scope = 'row';
            if (!initial) addText(tr, 'td', display(change.antes));
            addText(tr, 'td', display(change.despues));
          });
        };
        details.addEventListener('toggle', () => { if (details.open) buildDetails(); });
        details.open = expanded.has(String(event.id)); if (details.open) buildDetails(); entry.append(details);
      }
      body.append(entry);
    });
    if (result.hay_mas) {
      const more = node('button', 'Cargar eventos anteriores', 'stock-btn stock-btn--soft');
      more.type = 'button';
      more.dataset.historyMore = '1';
      const key = `${activeId}:${result.siguiente}`; more.disabled = olderHistoryRequests.has(key);
      more.addEventListener('click', async () => {
        const id = activeId; more.disabled = true;
        try {
          let request = olderHistoryRequests.get(key);
          if (!request) {
            request = (async () => { const response = await fetch(`actions/inventario.php?id=${id}&antes_de=${result.siguiente}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } }); const data = await response.json(); if (!data.ok) throw new Error(data.message || 'No se pudo consultar.'); return data; })();
            olderHistoryRequests.set(key, request);
          }
          const older = await request;
          if (historyCache.get(id) !== result) return;
          const combined = { ...older, historial: [...new Map([...result.historial, ...older.historial].map(event => [String(event.id), event])).values()] };
          historyCache.set(id, combined);
          if (activeId === id && activeMode === 'history') { const scroll = body.scrollTop; renderHistory(combined); body.scrollTop = scroll; body.querySelector('[data-history-more]')?.focus({ preventScroll: true }); }
        } catch (error) { if (activeId === id && activeMode === 'history') { const button = body.querySelector('[data-history-more]'); if (button) { button.disabled = false; button.textContent = 'Reintentar cargar eventos anteriores'; } } }
        finally { olderHistoryRequests.delete(key); }
      });
      body.append(more);
    }
  };
  const history = async id => {
    show(id, rows[id]?.codigo_envio || rows[id]?.doc_fiscal || `Encomienda ${id}`, 'history');
    body.replaceChildren(node('p', 'Consultando historial...', 'enc-history-empty'));
    if (historyCache.has(id)) { renderHistory(historyCache.get(id)); return; }
    let request = historyRequests.get(id);
    if (!request) {
      request = (async () => {
        const response = await fetch(`actions/inventario.php?id=${id}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        const result = await response.json();
        if (!result.ok) throw new Error(result.message || 'No se pudo consultar.');
        return result;
      })();
      historyRequests.set(id, request);
    }
    try {
      const result = await request;
      if (historyRequests.get(id) !== request) return;
      historyCache.set(id, result);
      if (activeId === id && activeMode === 'history') renderHistory(result);
    } catch (error) {
      if (activeId === id && activeMode === 'history') {
        body.replaceChildren(node('p', 'No se pudo consultar el historial. Puedes volver a intentarlo.', 'enc-history-empty'));
        const retry = node('button', 'Reintentar', 'stock-btn stock-btn--soft'); retry.type = 'button'; retry.addEventListener('click', () => history(id)); body.append(retry);
      }
    }
    finally { if (historyRequests.get(id) === request) historyRequests.delete(id); }
  };
  root.addEventListener('click', event => {
    const info = event.target.closest('[data-inventory-info]');
    const historyButton = event.target.closest('[data-inventory-history]');
    if (info) { modalOpener = info; information(Number(info.dataset.inventoryInfo)); }
    else if (historyButton) { modalOpener = historyButton; history(Number(historyButton.dataset.inventoryHistory)); }
  });
  element.querySelectorAll('[data-inventory-mode]').forEach(button => button.addEventListener('click', () => {
    if (!activeId || button.dataset.inventoryMode === activeMode) return;
    if (button.dataset.inventoryMode === 'history') history(activeId); else information(activeId);
  }));
  element.addEventListener('hidden.bs.modal', () => { rememberHistoryView(); activeId = 0; activeMode = ''; if (modalOpener?.isConnected) modalOpener.focus({ preventScroll: true }); modalOpener = null; });
  root.dataset.inventoryReady = '1';
  } catch (error) {
    const message = 'No se pudo cargar la vista del inventario. Vuelve a pulsar Buscar para intentarlo de nuevo.';
    const tbody = root.querySelector('.enc-inventory-table tbody');
    if (tbody) {
      const tr = document.createElement('tr'); const td = document.createElement('td');
      td.colSpan = 9; td.className = 'enc-inventory-empty'; td.textContent = message; tr.append(td); tbody.replaceChildren(tr);
    }
    root.querySelectorAll('[data-inventory-kpi]').forEach(kpi => { kpi.textContent = '-'; });
    const paymentContent = root.querySelector('[data-payment-content]'); if (paymentContent) paymentContent.hidden = true;
    const paymentStatus = root.querySelector('[data-payment-status]');
    if (paymentStatus) { paymentStatus.hidden = false; paymentStatus.textContent = 'No se pudo mostrar el resumen de cobros.'; }
    const count = root.querySelector('[data-inventory-count]'); if (count) count.textContent = 'No se pudo cargar';
    const button = root.querySelector('[data-inventory-excel]'); if (button) button.disabled = true;
    const status = root.querySelector('[data-inventory-export-status]'); if (status) { status.setAttribute('role', 'alert'); status.textContent = message; }
    console.error('No se pudo inicializar Inventario de encomiendas.', error.name);
  }
})();
