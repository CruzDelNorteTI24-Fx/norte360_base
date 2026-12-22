(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const data = JSON.parse($('mt-data').textContent);
  const {page, rows, acts, buses, today} = data;
  const can = (name) => data.perms.includes('m-' + name);
  const byBus = new Map(buses.map(b => [Number(b.id), b]));
  const results = $('mt-results'), dialog = $('mt-dialog'), filters = $('mt-filters');
  const hist = page.startsWith('historial_');
  const catalog = page === 'actividades';
  const board = page === 'index';
  const calendar = page === 'calendario';
  const pending = page === 'pendientes';
  const workshop = page === 'en_proceso';
  const selectable = (pending && (can('proceso') || can('anular'))) || (workshop && can('finalizar'));
  const selected = new Map();
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({
    '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'
  })[c]);
  const normal = value => String(value ?? '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
  const number = n => Number(n).toLocaleString('es-PE');
  const km = n => Number(n) ? number(n) + ' km' : '—';
  const day = value => String(value || '').slice(0,10);
  const date = value => value ? day(value).split('-').reverse().join('/') + String(value).slice(10,16) : '—';
  const name = b => b ? [b.numero, b.placa].filter(Boolean).join(' · ') : '';
  const busName = id => name(byBus.get(Number(id))) || 'Unidad #' + id;
  const statuses = ['Programado','En proceso','Realizado','Anulado','Reprogramado'];
  const state = r => Number(r.anulado) ? 'Anulado' : r.estado;
  const hue = s => ({Programado:'blue','En proceso':'amber',Realizado:'green',Anulado:'red',Reprogramado:'purple',
    Alta:'red',Media:'amber',Baja:'green',Atrasado:'red',Hoy:'blue',Próximo:'purple'}[s] || 'blue');
  const badge = s => `<span class="mt-tag mt-${hue(s)}">${esc(s)}</span>`;
  const urgency = r => r.fecha < today ? 'Atrasado' : r.fecha > today ? 'Próximo' : 'Hoy';
  const button = (cmd,label,icon='',kind='',value='') =>
    `<button type="button" class="mt-btn ${kind}" data-cmd="${cmd}" data-value="${esc(value)}">${icon ? `<i class="bi bi-${icon}"></i>` : ''}${esc(label)}</button>`;
  const option = (v,l) => `<option value="${esc(v)}">${esc(l)}</option>`;
  const field = (label, html, wide=false) => `<label class="mt-field ${wide?'mt-wide':''}"><span>${esc(label)}</span>${html}</label>`;
  const group = (list, key) => {
    const map = new Map();
    list.forEach(r => {
      const k = key(r);
      if (!map.has(k)) map.set(k, []);
      map.get(k).push(r);
    });
    return map;
  };
  const empty = (text='No hay registros para estos filtros.') => `<div class="mt-empty">${esc(text)}</div>`;
  const table = (headers, body) => `<div class="mt-scroll"><table class="mt-table"><thead><tr>${headers.map(h => `<th>${esc(h)}</th>`).join('')}</tr></thead><tbody>${body}</tbody></table></div>`;
  const busOptions = all => buses.filter(b => all || +b.activo).map(b => option(b.id,name(b))).join('');
  const base = (r) => ({
    ...r, estado:state(r), cuando:r.fin || r.inicio || r.fecha, lectura:r.salida ?? r.entrada ?? r.km,
    responsable:r.responsable || r.encargado || '', observacion:r.observacion || r.observacionInicial || ''
  });
  function events(r) {
    const output = [];
    const add = (estado, cuando, lectura) => {
      if (cuando) output.push({...base(r),estado,cuando,lectura});
    };
    add('Programado', r.fecha, r.km);
    add('En proceso', r.inicio, r.entrada);
    add('Realizado', r.fin, r.salida);
    if (state(r)==='Anulado') add('Anulado', r.anulacion || r.fecha, r.km);
    if (state(r)==='Reprogramado') add('Reprogramado', r.fecha, r.km);
    return output;
  }
  const source = catalog ? acts : hist ? rows.flatMap(events) : rows.map(base);
  const lookup = new Map((catalog ? acts : rows).map(r => [String(r.id),r]));
  const query = new URLSearchParams(location.search);
  let filtered = [], late = [], pageNum = 1, dayRows = [];
  const pageSize = 60;
  let sending = false;
  const status = $('mt-status');
  function notice(text, error=false) {
    status.className = error ? 'mt-error' : 'mt-success';
    status.textContent = text;
  }
  const tools = $('mt-tools');
  tools.innerHTML =
    (catalog && can('actividades') ? button('activity','Nueva actividad','plus-lg','mt-primary') : '') +
    (page === 'programacion' && can('programar') ? button('schedule','Programar trabajo','plus-lg','mt-primary') : '') +
    (board && can('programar') ? '<a class="mt-btn mt-primary" href="programacion.php?nuevo=1"><i class="bi bi-plus-lg"></i>Programar</a>' : '') +
    button('reload','Actualizar','arrow-clockwise') + button('pdf','PDF','file-earmark-pdf');
  const range = !board && !calendar && !catalog;
  filters.innerHTML =
    field('Buscar', '<input id="mt-search" type="search" autocomplete="off" placeholder="'+(catalog?'Actividad o descripción':'Actividad, placa o correlativo')+'">') +
    field('Unidad', `<select id="mt-bus">${option('','Todas las unidades')}${busOptions(true)}</select>`) +
    (catalog ? field('Criticidad', `<select id="mt-level">${option('','Todas')}${['Alta','Media','Baja'].map(v=>option(v,v)).join('')}</select>`) : '') +
    (pending || board ? field('Vencimiento', `<select id="mt-due">${option('','Todos')}${['Atrasado','Hoy','Próximo'].map(s=>option(s,s)).join('')}</select>`) : '') +
    (calendar || hist || page==='programacion' ? field('Estado',`<select id="mt-state">${option('','Todos')}${statuses.map(s=>option(s,s)).join('')}</select>`) : '') +
    (range ? field('Desde','<input id="mt-from" type="date">')+field('Hasta','<input id="mt-to" type="date">') : '') +
    (calendar ? field('Mes',`<input id="mt-month" type="month" value="${today.slice(0,7)}">`) : '') +
    button('reset','Limpiar','x-lg');
  if (query.has('bus')) $('mt-bus').value = query.get('bus');
  if (query.has('q')) $('mt-search').value = query.get('q');
  if (query.has('vence') && $('mt-due')) $('mt-due').value = query.get('vence');
  if (page==='historial_fecha') $('mt-from').value = $('mt-to').value = today;
  function filterRows() {
    const text = normal($('mt-search').value.trim()), bus = $('mt-bus').value;
    const from = $('mt-from')?.value, to = $('mt-to')?.value, level = $('mt-level')?.value;
    const phase = $('mt-state')?.value, due = $('mt-due')?.value;
    const month = $('mt-month')?.value || today.slice(0,7);
    filtered = source.filter(r => {
      if (catalog) {
        return (!bus || r.ambito==='Todos los buses' || r.buses.includes(+bus)) &&
          (!level || level===r.nivel) && normal([r.nombre,r.descripcion,...r.buses.map(busName)].join(' ')).includes(text);
      }
      const ref = day(hist ? r.cuando : workshop ? r.inicio : page==='realizados' ? r.fin : r.fecha);
      return (!bus || +r.bus===+bus) && (!phase || r.estado===phase) &&
        (!due || (r.estado==='Programado' && due===urgency(r))) &&
        (!from || ref>=from) && (!to || ref<=to) && (!calendar || ref.startsWith(month)) &&
        normal([busName(r.bus),r.nombre,r.codigo,r.responsable,r.observacion].join(' ')).includes(text);
    });
    if (!catalog && !board && !calendar && !pending) {
      filtered.sort((a,b) => String(page==='programacion'?b.fecha:b.cuando).localeCompare(String(page==='programacion'?a.fecha:a.cuando)) || b.id-a.id);
    }
    if (pending) filtered.sort((a,b) => a.fecha.localeCompare(b.fecha));
  }
  function open(title,body,footer='') {
    dialog.innerHTML = `<header><h2 id="mt-dialog-title">${esc(title)}</h2>${button('close','Cerrar','x-lg')}</header>
      <div class="mt-modal-body">${body}</div>${footer ? `<footer>${footer}</footer>` : ''}`;
    if (!dialog.open) dialog.showModal();
    dialog.scrollTop = 0;
  }
  const detailLink = r => `<button type="button" class="mt-link" data-cmd="detail" data-value="${+r.id}">${esc(r.nombre)}</button>`;
  function noteLink(r) {
    if (+r.nota) return `<span class="mt-note">Nota de salida #${+r.nota}</span>`;
    if (data.almacen && +r.grupo && r.codigo && state(r)==='En proceso') {
      return `<a class="mt-btn" href="../01_almacen/formulario_movalm.php?mnt=${+r.grupo}"><i class="bi bi-box-arrow-up-right"></i>Generar nota de salida</a>`;
    }
    return '';
  }
  function detail(r) {
    const info = [
      ['Unidad',busName(r.bus)],['Actividad',r.nombre],['Programación',date(r.fecha)],['Km programado',km(r.km)],
      ['Correlativo',r.codigo],['Responsable',r.responsable || r.encargado],
      ['Inicio',date(r.inicio)],['Km al ingreso',km(r.entrada)],['Cierre',date(r.fin)],['Km al cierre',km(r.salida)],
      ['Fecha anterior',date(r.anterior)],['Anulación',date(r.anulacion)],
      ['Observación inicial',r.observacionInicial],['Observación',r.observacion]
    ];
    open('Trabajo #' + r.id, badge(state(r)) + `<dl class="mt-details">${info.filter(([,v])=>v && v!=='—').map(([k,v])=>
        `<div><dt>${k}</dt><dd>${esc(v)}</dd></div>`).join('')}</dl>`,
      noteLink(r) + (state(r)==='Programado' && can('programar') ? button('schedule','Editar','pencil','',r.id) : '') +
      `<a class="mt-btn" href="historial_bus.php?bus=${+r.bus}">Historial de la unidad</a>`);
  }
  function cards(list) {
    return list.map(r => `<article class="mt-work"><div><b>${esc(busName(r.bus))}</b><small>${esc(r.codigo || '#'+r.id)}</small></div>
      ${detailLink(r)}<small>${date(r.cuando)} · ${km(r.lectura)}</small>
      ${r.responsable ? `<small>${esc(r.responsable)}</small>` : ''}</article>`).join('') || empty('Sin trabajos');
  }
  function renderBoard() {
    const scheduled = filtered.filter(r=> r.estado==='Programado');
    late = scheduled.filter(r=>r.fecha<today);
    const recent = phase => filtered.filter(r=>r.estado===phase).sort((a,b)=>String(b.cuando).localeCompare(String(a.cuando)));
    const lanes = [
      ['Próximos','purple','calendar-week',scheduled.filter(r=>r.fecha>today),'pendientes.php?vence=Próximo'],
      ['Para hoy','blue','calendar-check',scheduled.filter(r=>r.fecha===today),'pendientes.php?vence=Hoy'],
      ['En proceso','amber','tools',recent('En proceso'),'en_proceso.php'],
      ['Realizados','green','check2-circle',recent('Realizado'),'realizados.php']
    ];
    results.innerHTML = `<div class="mt-summary"><strong>${date(today)} · ${number(filtered.length)} trabajos</strong>
        ${button('late',late.length===1?'1 atrasado':late.length+' atrasados','exclamation-triangle',late.length?'mt-danger':'')}</div>
      <div class="mt-board">${lanes.map(([title,color,icon,list,url])=>{
        const link = new URL(url,document.baseURI);
        if ($('mt-bus').value) link.searchParams.set('bus',$('mt-bus').value);
        if ($('mt-search').value) link.searchParams.set('q',$('mt-search').value);
        return `<section class="mt-lane mt-${color}"><h2><i class="bi bi-${icon}"></i>${title}<span>${number(list.length)}</span></h2>
         <div class="mt-stack">${cards(list.slice(0,24))}</div><a href="${esc(link.href)}">Ver ${list.length>24?'todos · ':''}${title.toLowerCase()} →</a></section>`;
      }).join('')}</div>`;
  }
  function renderCalendar() {
    const month = $('mt-month').value || today.slice(0,7);
    const [year,m] = month.split('-').map(Number);
    const first = new Date(year,m-1,1);
    const gap = (first.getDay()+6)%7, n = new Date(year,m,0).getDate();
    const slots = group(filtered, r => r.fecha);
    let cells = '<div class="mt-void"></div>'.repeat(gap);
    for (let i=1;i<=n;i++) {
      const iso = month+'-'+String(i).padStart(2,'0');
      const list = slots.get(iso) || [];
      cells += `<button class="mt-day ${iso===today?'mt-today':''}" data-cmd="day" data-value="${iso}" ${list.length?'':'disabled'}>
        <b>${i}</b>${[...group(list,r=>r.estado)].map(([s,a])=>`<span class="mt-tag mt-${hue(s)}">${a.length} ${esc(s)}</span>`).join('')}</button>`;
    }
    results.innerHTML = `<div class="mt-summary">${button('prevMonth','Anterior','chevron-left')}
      <strong>${first.toLocaleDateString('es-PE',{month:'long',year:'numeric'})} · ${filtered.length} trabajos</strong>${button('nextMonth','Siguiente','chevron-right')}</div>
      <div class="mt-scroll"><div class="mt-calendar">${['Lun','Mar','Mié','Jue','Vie','Sáb','Dom'].map(d=>`<strong>${d}</strong>`).join('')}${cells}</div></div>`;
  }

  function scopeText(a) {
    return a.ambito === 'Todos los buses' ? a.ambito : a.buses.map(busName).join(', ') || 'Revisar unidades';
  }
  function renderCatalog(list) {
    return table(['Actividad','Criticidad','Intervalo','Unidades',''], list.map(a =>
      `<tr><td><strong>${esc(a.nombre)}</strong><small>${esc(a.descripcion)}</small></td><td>${badge(a.nivel)}</td>
      <td>${[+a.dias ? number(a.dias)+' días':'', +a.km ? km(a.km):''].filter(Boolean).join(' / ')}</td>
      <td>${esc(scopeText(a))}</td><td>${can('actividades') ? button('activity','Editar','pencil','',a.id) : ''}</td></tr>`).join(''));
  }
  const selectBox = r => `<input type="checkbox" data-pick="${+r.id}" aria-label="Seleccionar trabajo ${+r.id}" ${selected.has(+r.id)?'checked':''}>`;
  function renderJobs(list) {
    const schedule = page==='programacion';
    const groups = group(list,r=>pending ? String(r.bus) : `${r.bus}-${r.grupo || 'sin'}`);
    if (schedule) return table(['Unidad','Actividad','Fecha programada','Kilometraje','Estado',''],list.map(r=>
      `<tr><td>${esc(busName(r.bus))}</td><td>${detailLink(r)}</td><td>${date(r.fecha)}</td><td>${km(r.km)}</td>
        <td>${badge(r.estado)}</td><td>${can('programar') && r.estado==='Programado' ? button('schedule','Editar','pencil','',r.id):''}</td></tr>`).join(''));
    return [...groups.values()].map(items=>{
      const r = items[0];
      const columns = ['Actividad',pending?'Programado':workshop?'Inicio':'Cierre','Kilometraje',pending?'Vencimiento':'Observación'];
      if (selectable) columns.unshift('');
      return `<section class="mt-batch"><div class="mt-batch-title"><h2>${esc(busName(r.bus))}</h2>
        ${pending ? '' : `<b>${esc(r.codigo || 'Sin correlativo')}</b><span>${esc(r.responsable)}</span>${noteLink(r)}`}
        ${selectable ? button('group','Seleccionar visibles','check2-all','',items.map(i=>i.id).join(',')) : ''}</div>
        ${table(columns,items.map(i=>`<tr>${selectable?`<td>${selectBox(i)}</td>`:''}
           <td>${detailLink(i)}</td><td>${date(i.cuando)}</td><td>${km(i.lectura)}</td>
           <td>${pending?badge(urgency(i)):esc(i.observacion||'—')}</td></tr>`).join(''))}</section>`;
    }).join('');
  }
  function renderHistory(list) {
    const byDate = page==='historial_fecha';
    return [...group(list,r=>byDate ? day(r.cuando) : r.bus)].map(([key,items])=>
      `<section class="mt-batch"><div class="mt-batch-title"><h2>${esc(byDate?date(key):busName(key))}</h2><span>${items.length} eventos</span></div>
      <ol class="mt-timeline">${items.map(r=>`<li class="mt-${hue(r.estado)}">
        <div><b>${date(r.cuando)}</b>${badge(r.estado)}</div>
        <div>${detailLink(r)}<small>${esc([byDate?busName(r.bus):'',r.codigo,r.responsable].filter(Boolean).join(' · '))}</small></div>
        <span>${km(r.lectura)}</span><span>${esc(r.observacion || '—')}</span></li>`).join('')}</ol></section>`).join('');
  }
  function selectionBar() {
    const bar = $('mt-selection');
    bar.hidden = selected.size===0;
    if (!selected.size) return;
    bar.innerHTML = `<strong>${selected.size} seleccionados · ${esc(busName(selected.values().next().value.bus))}</strong>` +
      button('clear','Quitar selección') + (pending && can('anular') ? button('anular','Anular','x-circle','mt-danger') : '') +
      (pending && can('proceso') ? button('iniciar','Iniciar trabajo','play-circle','mt-primary') : '') +
      (workshop && can('finalizar') ? button('finalizar','Cerrar trabajo','check-circle','mt-primary') : '');
  }
  function select(ids, on) {
    const first = selected.values().next().value;
    const chosen = ids.map(id=>lookup.get(String(id)));
    if (on && first && chosen.some(r=>+r.bus!==+first.bus || (workshop && r.grupo!==first.grupo))) {
      open('Revisa la selección','Selecciona trabajos de una sola unidad y del mismo correlativo.');
    } else {
      for (const r of chosen) on ? selected.set(+r.id,r) : selected.delete(+r.id);
    }
    results.querySelectorAll('[data-pick]').forEach(el=>{el.checked = selected.has(+el.dataset.pick);});
    selectionBar();
  }
  function render(reset=true) {
    if (reset) { selected.clear(); pageNum=1; }
    selectionBar();
    filterRows();
    if (board) return renderBoard();
    if (calendar) return renderCalendar();
    const count = filtered.length;
    const pages = Math.max(1,Math.ceil(count/pageSize));
    const list = filtered.slice((pageNum-1)*pageSize,pageNum*pageSize);
    results.innerHTML = `<div class="mt-summary"><strong>${number(count)} ${catalog?'actividades':hist?'eventos':'trabajos'}</strong>
      ${pages>1?`<div class="mt-actions">${pageNum>1?button('prev','Anterior'):''} ${pageNum} de ${pages} ${pageNum<pages?button('next','Siguiente'):''}</div>`:''}</div>` +
      (!count ? empty() : catalog ? renderCatalog(list) : hist ? renderHistory(list) : renderJobs(list));
  }
  const input = (key,value='',attrs='') => `<input name="${key}" value="${esc(value)}" ${attrs}>`;
  const numInput = (key,value=0,min=0) => input(key,value,`type="number" min="${min}" max="2147483647" step="1" required`);
  const textArea = (key,value='') => `<textarea rows="3" name="${key}" maxlength="4000">${esc(value)}</textarea>`;
  function form(title,body,action,label,extra={}) {
    open(title,`<form id="mt-form"><div class="mt-grid">${body}</div>
      <p role="alert" id="mt-feedback"></p><div class="mt-actions">${button('close','Cancelar')}
      <button class="mt-btn ${action==='anular'?'mt-danger':'mt-primary'}" type="submit">${label}</button></div></form>`);
    const formEl = $('mt-form');
    const envio = Array.from(crypto.getRandomValues(new Uint32Array(4))).join('-');
    formEl.onsubmit = async event => {
      event.preventDefault();
      if (sending) return;
      const values = new FormData(formEl);
      const payload = {accion:action,envio,...extra,...Object.fromEntries(values)};
      if (action==='actividad') payload.buses = values.getAll('buses');
      if (action==='programar' && payload.actividad==='libre') payload.actividad = 0;
      sending = true;
      dialog.querySelectorAll('button').forEach(b=>{b.disabled=true;});
      $('mt-feedback').textContent='Guardando…';
      try {
        const response = await fetch('api/guardar.php',{
          method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':data.csrf},
          body: JSON.stringify(payload)
        });
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar.');
        const url = new URL(location.href);
        url.searchParams.delete('nuevo');
        url.searchParams.delete('editar');
        try { sessionStorage.setItem('n360-mnt-ok',result.message); } catch {}
        location.replace(url.href);
      } catch (err) {
        $('mt-feedback').textContent = err instanceof SyntaxError ? 'Respuesta inesperada. Actualiza la página y revisa tu sesión.' : err.message;
        sending=false;
        dialog.querySelectorAll('button').forEach(b=>{b.disabled=false;});
      }
    };
    return formEl;
  }
  function activity(a={}) {
    const el = form(a.id?'Editar actividad':'Nueva actividad',
      field('Actividad',input('nombre',a.nombre,'maxlength="200" required'),true) +
      field('Criticidad',`<select name="nivel">${['Alta','Media','Baja'].map(v=>option(v,v)).join('')}</select>`) +
      field('Aplicación',`<select name="ambito">${['Todos los buses','Buses seleccionados'].map(v=>option(v,v)).join('')}</select>`) +
      field('Intervalo en días',numInput('dias',a.dias)) + field('Intervalo en kilómetros',numInput('km',a.km)) +
      `<div class="mt-wide" id="mt-scope"><strong>Unidades activas</strong><div class="mt-picks">
       ${buses.filter(b=>+b.activo).map(b=>`<label><input type="checkbox" name="buses" value="${+b.id}" ${a.buses?.includes(+b.id)?'checked':''}> ${esc(name(b))}</label>`).join('')}</div></div>` +
      field('Descripción',textArea('descripcion',a.descripcion),true),
      'actividad','Guardar actividad',{id:a.id||0,version:a.version});
    el.elements.nivel.value = a.nivel || 'Media';
    const scope = el.elements.ambito;
    scope.value = a.ambito || 'Todos los buses';
    scope.onchange = () => { $('mt-scope').hidden = scope.value==='Todos los buses'; };
    scope.onchange();
  }
  function schedule(r={}) {
    const el = form(r.id?'Editar programación':'Programar trabajo',
      field('Unidad',`<select name="bus" required>${option('','Selecciona una unidad')}${busOptions(false)}</select>`,true) +
      field('Actividad', '<select name="actividad" required></select>',true) +
      field('Descripción del trabajo',input('nombre',r.nombre,'maxlength="200" required'),true) +
      field('Fecha programada',input('fecha',r.fecha||today,'type="date" required')) +
      field('Kilometraje programado',numInput('km',r.km)) +
      '<p class="mt-wide" id="mt-interval"></p>',
      'programar','Guardar programación',{id:r.id||0,version:r.version});
    const {bus,actividad,nombre} = el.elements;
    bus.value = r.bus || $('mt-bus').value;
    actividad.onchange = () => {
      nombre.disabled = actividad.value!=='libre';
      nombre.parentElement.hidden = nombre.disabled;
      const a = acts.find(a=> +a.id===+actividad.value);
      $('mt-interval').textContent = a ? [a.nivel && 'Criticidad '+a.nivel, +a.dias && a.dias+' días', +a.km && km(a.km)].filter(Boolean).join(' · ') : '';
    };
    bus.onchange = () => {
      actividad.innerHTML = option('','Selecciona una actividad')+option('libre','Escribir actividad libre')+
        acts.filter(a=>a.ambito==='Todos los buses'||a.buses.includes(+bus.value)).map(a=>option(a.id,a.nombre)).join('');
      actividad.onchange();
    };
    bus.onchange();
    if (r.id) actividad.value = +r.actividad ? r.actividad : 'libre';
    actividad.onchange();
  }
  function transition(action) {
    const list = [...selected.values()], first = list[0];
    if (!first) return;
    const last = +data.ultimo?.[first.bus] || 0;
    const initial = Math.max(...list.map(r=>+(r.entrada??r.km)),1);
    const title = {iniciar:'Iniciar trabajo',finalizar:'Cerrar trabajo',anular:'Anular programación'}[action];
    const summary = `<div class="mt-wide"><b>${esc(busName(first.bus))} ${esc(first.codigo)}</b>
       <ul>${list.map(r=>`<li>#${+r.id} · ${esc(r.nombre)}</li>`).join('')}</ul></div>`;
    let fields = '';
    if (action==='iniciar') {
      fields = field('Responsable',input('responsable','','maxlength="50" required'))+
        field('Km al ingreso',numInput('km','',last+1)) +
        `<p class="mt-wide">Último cierre registrado · ${km(last)}</p>`;
    } else if (action==='finalizar') {
      fields = field('Km al cierre',numInput('km',initial,initial))+
        `<div>${esc(first.responsable || first.encargado)}<br>${noteLink(first) || 'Sin nota de salida · opcional'}</div>`;
    } else fields = '<p class="mt-wide">Los trabajos se conservarán en el historial como anulados.</p>';
    form(title,summary+fields+field('Observación',textArea('observacion'),true),action,title,
      {bus:first.bus,seleccion:Object.fromEntries(list.map(r=>[r.id,r.version]))});
  }

  function pdf(list,title) {
    if (!list.length) return open('Sin datos','No hay registros para exportar.');
    if (!window.jspdf?.jsPDF || !window.jspdf.jsPDF.API.autoTable) {
      return open('PDF no disponible','No se cargó el componente para crear el PDF. Comprueba la conexión y vuelve a cargar la página.');
    }
    const doc = new window.jspdf.jsPDF({orientation:'landscape',unit:'mm',format:'a4'});
    const head = catalog ? ['Actividad','Criticidad','Días','Km','Ámbito','Descripción'] :
      ['Unidad','Actividad','Estado',hist?'Evento':'Programado','Inicio','Cierre','Km','Correlativo','Responsable','Nota','Observación'];
    const body = list.map(r=> catalog ?
      [r.nombre,r.nivel,r.dias,r.km,scopeText(r),r.descripcion] :
      [busName(r.bus),r.nombre,(r.estado==='Programado' && !hist) ? urgency(r) : r.estado,
       date(hist?r.cuando:r.fecha),date(r.inicio),date(r.fin),km(r.lectura),r.codigo||'',r.responsable,r.nota||'',r.observacion]);
    doc.autoTable({head:[head],body,margin:{top:24,bottom:14,left:10,right:10},
      styles:{fontSize:8,cellPadding:1.8,overflow:'linebreak'},headStyles:{fillColor:[24,57,101]},
      alternateRowStyles:{fillColor:[241,246,251]},didDrawPage:({pageNumber})=>{
        doc.setTextColor(24,57,101).setFontSize(14).text('Norte360  /  Mantenimiento',10,11);
        doc.setFontSize(10).text(title+'   ·   '+list.length+' registros',10,18);
        doc.setFontSize(9).text(date(today)+'   |   Página '+pageNumber,287,202,{align:'right'});
      }});
    doc.save('Mantenimiento_'+page+'_'+today+'.pdf');
  }
  document.querySelector('.mt-page').addEventListener('click', e=>{
    const target = e.target.closest('[data-cmd]');
    if (!target || sending) return;
    const {cmd,value} = target.dataset;
    const row = lookup.get(value);
    switch (cmd) {
      case 'close': dialog.close(); break;
      case 'detail': detail(row); break;
      case 'late': open('Mantenimientos atrasados',cards(late),late.length ? button('latePdf','Descargar PDF','file-earmark-pdf'):''); break;
      case 'day':
        dayRows = filtered.filter(r=>r.fecha===value);
        open('Programados para '+date(value),dayRows.map(r=>badge(r.estado)+cards([r])).join(''),button('dayPdf','Descargar PDF')); break;
      case 'pdf': pdf(filtered,data.title); break;
      case 'latePdf': pdf(late,'Atrasados'); break;
      case 'dayPdf': pdf(dayRows,'Calendario · '+date(dayRows[0].fecha)); break;
      case 'prevMonth': case 'nextMonth': {
        const el = $('mt-month');
        const [y,m] = (el.value || today.slice(0,7)).split('-').map(Number);
        const dt = new Date(y,m-1+(cmd==='prevMonth'?-1:1),1);
        el.value = dt.getFullYear()+'-'+String(dt.getMonth()+1).padStart(2,'0');
        render(); break;
      }
      case 'prev': case 'next': pageNum += cmd==='prev'?-1:1; render(false); break;
      case 'activity': if (can('actividades')) activity(row); break;
      case 'schedule':
        if (!can('programar')) break;
        if (page!=='programacion') location.assign('programacion.php?editar='+Number(value));
        else schedule(row);
        break;
      case 'anular': case 'iniciar': case 'finalizar': transition(cmd); break;
      case 'group': {
        const ids = value.split(',').map(Number);
        select(ids,!ids.every(id=>selected.has(id))); break;
      }
      case 'clear': selected.clear(); render(false); break;
      case 'reload': location.reload(); break;
      case 'reset':
        filters.querySelectorAll('input,select').forEach(node=>{node.value=node.type==='month'?today.slice(0,7):'';});
        render(); break;
    }
  });
  dialog.addEventListener('cancel',e=>{if (sending) e.preventDefault();});
  filters.addEventListener('input',()=>render());
  results.addEventListener('change',e=>{
    if (e.target.dataset.pick) select([+e.target.dataset.pick],e.target.checked);
  });
  render();
  try {
    const message = sessionStorage.getItem('n360-mnt-ok');
    if (message) { notice(message); sessionStorage.removeItem('n360-mnt-ok'); }
  } catch {}
  if (page==='programacion' && query.has('nuevo') && can('programar')) schedule();
  if (page==='programacion' && query.has('editar') && can('programar')) {
    const r = lookup.get(query.get('editar'));
    if (r && state(r)==='Programado') schedule(r);
    else notice('El trabajo ya no está disponible para edición.',true);
  }
})();
