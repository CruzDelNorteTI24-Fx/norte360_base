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
  const completed = page === 'realizados';
  const service = pending || workshop || completed;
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
  const icon = key => `<i aria-hidden="true" class="bi bi-${key}"></i>`;
  const button = (cmd,label,symbol='',kind='',value='') =>
    `<button type="button" class="mt-btn ${kind}" data-cmd="${cmd}" data-value="${esc(value)}">${symbol ? icon(symbol) : ''}${esc(label)}</button>`;
  const editButton = (cmd,item) => {
    const label = cmd==='activity' ? 'Editar actividad ' + item.nombre : 'Editar programación #' + item.id + ' · ' + item.nombre;
    return `<button type="button" class="mt-btn mt-edit" data-cmd="${cmd}" data-value="${esc(item.id)}"
      title="Editar" aria-label="${esc(label)}">${icon('pencil-square')}</button>`;
  };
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
  const empty = (text='No hay registros para estos filtros.') => `<div class="mt-empty">${icon('inbox')}${esc(text)}</div>`;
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

  const fact = (key,text) => `<span class="mt-fact">${icon(key)}${esc(text)}</span>`;
  const quantity = (n,one,many) => number(n)+' '+(Number(n)===1?one:many);
  const jobs = n => quantity(n,'trabajo','trabajos');
  const byUnit = list => group(list, r=>String(r.bus));
  const byOrder = list => {
    const groups = group(list,r=>r.grupo || null);
    return [...groups.values()].sort(([a],[b])=>
      Number(!a.grupo)-Number(!b.grupo) ||
      String(b.fechaGrupo || '').localeCompare(String(a.fechaGrupo || '')) || b.grupo-a.grupo);
  };
  const codeOf = r => r.codigo || (r.grupo ? 'Correlativo #'+r.grupo : 'Sin correlativo');
  const dayDiff = value => (Date.parse(today)-Date.parse(day(value)))/86400000;
  // Ambas marcas vienen del servidor en hora de Lima. Evitar la zona del navegador.
  const timeInLima = value => Date.parse(String(value).replace(' ','T')+'-05:00');
  const now = timeInLima(data.now || today+' 00:00:00');
  const elapsed = r => {
    const value = r.estado==='Realizado' ? r.fin : r.inicio;
    if (!value) return '';
    const days = dayDiff(value);
    if (days<0 || !Number.isFinite(days)) return '';
    if (days===0) return r.estado==='Realizado' ? 'Cerrado hoy' : 'Iniciado hoy';
    const period = quantity(days,'día','días');
    return r.estado==='Realizado' ? 'Cerrado hace '+period : period+' en proceso';
  };
  const unit = id => {
    const b = byBus.get(+id);
    return `<span class="mt-unit">${icon('bus-front')}<strong>${esc(b?.numero || 'Unidad #'+id)}</strong>${b?.placa?`<span>${esc(b.placa)}</span>`:''}</span>`;
  };
  function summary(controls='') {
    const text = catalog ? quantity(filtered.length,'actividad','actividades') :
      hist ? quantity(filtered.length,'evento','eventos') : quantity(filtered.length,'trabajo','trabajos');
    const units = new Set(filtered.map(r=>r.bus)).size;
    const detail = catalog || !units ? '' : `<span>${quantity(units,'unidad','unidades')}</span>`;
    return `<div class="mt-summary"><div role="status"><strong>${text}</strong>${detail}</div>
        <div class="mt-actions">${controls}</div></div>`;
  }
  let focusLane = '';
  $('mt-context').innerHTML = fact('calendar3',new Date(today+'T12:00:00').toLocaleDateString('es-PE',{weekday:'long',day:'numeric',month:'long',year:'numeric'}));
  const tools = $('mt-tools');
  tools.innerHTML =
    (catalog && can('actividades') ? button('activity','Nueva actividad','plus-lg','mt-primary') : '') +
    (page === 'programacion' && can('programar') ? button('schedule','Programar trabajo','plus-lg','mt-primary') : '') +
    (board && can('programar') ? `<a class="mt-btn mt-primary" href="programacion.php?nuevo=1">${icon('plus-lg')}Programar</a>` : '') +
    button('reload','Actualizar','arrow-clockwise') + button('pdf','Exportar PDF','file-earmark-pdf');
  const range = !board && !calendar && !catalog;
  filters.innerHTML =
    field('Buscar', '<input id="mt-search" type="search" autocomplete="off" placeholder="'+(catalog?'Actividad o descripción':'Actividad, placa o correlativo')+'">') +
    field('Unidad', `<select id="mt-bus">${option('','Todas')}${busOptions(true)}</select>`) +
    (catalog ? field('Criticidad', `<select id="mt-level">${option('','Todas')}${['Alta','Media','Baja'].map(v=>option(v,v)).join('')}</select>`) : '') +
    (pending || board ? field('Vencimiento', `<select id="mt-due">${option('','Todos')}${['Atrasado','Hoy','Próximo'].map(s=>option(s,s)).join('')}</select>`) : '') +
    (hist || page==='programacion' ? field('Estado',`<select id="mt-state">${option('','Todos')}${statuses.map(s=>option(s,s)).join('')}</select>`) : '') +
    (range ? field('Desde','<input id="mt-from" type="date">')+field('Hasta','<input id="mt-to" type="date">') : '') +
    (calendar ? field('Mes',`<input id="mt-month" type="month" value="${today.slice(0,7)}">`) : '') +
    button('reset','Limpiar','x-circle') +
    (calendar ? `<div class="mt-states" role="group" aria-label="Estados del calendario">
      <label><input id="mt-all-states" type="checkbox" checked>Todos <strong></strong></label>
      ${statuses.map(s=>`<label class="mt-${hue(s)}"><input type="checkbox" data-state="${s}" checked>
        ${s} <strong></strong></label>`).join('')}</div>` : '');
  const stateChecks = [...filters.querySelectorAll('[data-state]')];
  const symbols = {search:'search',bus:'bus-front',level:'flag',due:'clock',state:'funnel',month:'calendar3',from:'calendar3',to:'calendar3'};
  filters.querySelectorAll('.mt-field').forEach(label=>{
    const key=label.lastElementChild.id.slice(3);
    label.firstElementChild.insertAdjacentHTML('afterbegin',icon(symbols[key]));
  });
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
    if (calendar) {
      const selectedStates = new Set(stateChecks.filter(el=>el.checked).map(el=>el.dataset.state));
      const counts = group(filtered,r=>r.estado);
      const all = $('mt-all-states');
      all.checked = selectedStates.size===stateChecks.length;
      all.indeterminate = !all.checked && selectedStates.size>0;
      all.nextElementSibling.textContent = number(filtered.length);
      for (const el of stateChecks) el.nextElementSibling.textContent = number(counts.get(el.dataset.state)?.length || 0);
      if (!all.checked) filtered = filtered.filter(r=>selectedStates.has(r.estado));
    }
    if (pending) filtered.sort((a,b) => String(a.fecha).localeCompare(String(b.fecha)) || a.id-b.id);
  }
  function open(title,body,footer='') {
    dialog.innerHTML = `<header><h2 id="mt-dialog-title">${esc(title)}</h2>${button('close','Cerrar','x-lg')}</header>
      <div class="mt-modal-body">${body}</div>${footer ? `<footer>${footer}</footer>` : ''}`;
    if (!dialog.open) dialog.showModal();
    dialog.scrollTop = 0;
  }
  const detailLink = r => `<button type="button" class="mt-link" data-cmd="detail" data-value="${+r.id}">${esc(r.nombre)}</button>`;
  function noteLink(r) {
    if (+r.nota) return `<span class="mt-note">${icon('receipt')}Nota de salida #${+r.nota}</span>`;
    if (data.almacen && +r.grupo && r.codigo && state(r)==='En proceso') {
      return `<a class="mt-btn" href="../01_almacen/formulario_movalm.php?mnt=${+r.grupo}"><i class="bi bi-box-arrow-up-right"></i>Generar nota de salida</a>`;
    }
    return '';
  }
  function detail(r) {
    const info = [
      ['Unidad',busName(r.bus)],['Actividad',r.nombre],['Programación',date(r.fecha)],['Km programado',km(r.km)],
      ['Correlativo',r.codigo],['Fecha del correlativo',date(r.fechaGrupo)],['Responsable',r.responsable || r.encargado],
      ['Inicio',date(r.inicio)],['Km al ingreso',km(r.entrada)],['Cierre',date(r.fin)],['Km al cierre',km(r.salida)],
      ['Fecha anterior',date(r.anterior)],['Anulación',date(r.anulacion)],
      ['Observación inicial',r.observacionInicial],['Observación',r.observacion]
    ];
    open('Trabajo #' + r.id, badge(state(r)) + `<dl class="mt-details">${info.filter(([,v])=>v && v!=='—').map(([k,v])=>
        `<div><dt>${k}</dt><dd>${esc(v)}</dd></div>`).join('')}</dl>`,
      noteLink(r) + (state(r)==='Programado' && can('programar') ? editButton('schedule',r) : '') +
      `<a class="mt-btn" href="historial_bus.php?bus=${+r.bus}">${icon('clock-history')}Historial de la unidad</a>`);
  }

  // Un encabezado por unidad. En cada orden se conservan los datos de cada actividad.
  function cards(list, showState=false) {
    return [...byUnit(list).values()].map(items=>
      `<article class="mt-work">
        <div>${unit(items[0].bus)}<span class="mt-amount">${jobs(items.length)}</span></div>
        ${byOrder(items).map(rows=>{
          const first=rows[0];
          const title=first.grupo ? `<div class="mt-work-order"><span class="mt-code">${esc(codeOf(first))}</span>
            ${first.encargado ? fact('person',first.encargado) : ''}</div>` : '';
          return title + rows.map(r=>{
            const delay = r.estado==='Programado' ? dayDiff(r.fecha) : 0;
            const age = ['En proceso','Realizado'].includes(r.estado) ? elapsed(r) : '';
            return `<div class="mt-work-row">
              ${showState?badge(r.estado):''}${detailLink(r)}
              <div class="mt-facts">${fact('hash',r.id)}${fact('calendar3',date(r.cuando))}${fact('speedometer2',km(r.lectura))}</div>
              ${delay>0?`<span class="mt-delay">${icon('clock-history')} ${quantity(delay,'día','días')} de atraso</span>`:''}
              ${age?fact('clock-history',age):''}
              ${r.responsable && r.responsable!==first.encargado ? fact('person',r.responsable) : ''}
            </div>`;
          }).join('');
        }).join('')}
      </article>`).join('') || empty('Sin trabajos');
  }
  function boardStack(key,list,href) {
    let sections = [['',list]];
    if (key==='En proceso' || key==='Realizado') {
      const periods = group(list,r=>{
        const ref = day(key==='Realizado'?r.fin:r.inicio);
        return !ref || ref>today ? 'Otras fechas' : ref===today ? 'Hoy' : 'Días anteriores';
      });
      sections=['Hoy','Días anteriores','Otras fechas'].map(label=>[label,periods.get(label)||[]]);
    }
    let more=false;
    const content = sections.map(([title,rows])=>{
      if (!rows.length) return '';
      const preview = groupedPages(rows, r=>String(r.bus),24)[0];
      more ||= preview.length<rows.length;
      return (title?`<h3 class="mt-period">${title}<span>${jobs(rows.length)}</span></h3>`:'')+cards(preview);
    }).join('');
    return `<div class="mt-stack">${content}</div>`+
      (more ? `<a href="${esc(href)}">Ver los ${jobs(list.length)} ${icon('arrow-right')}</a>` : '');
  }
  const lanes = [
    ['Atrasado','Atrasados','exclamation-triangle','pendientes.php?vence=Atrasado'],
    ['Hoy','Para hoy','calendar-check','pendientes.php?vence=Hoy'],
    ['Próximo','Próximos','calendar-week','pendientes.php?vence=Próximo'],
    ['En proceso','En proceso','tools','en_proceso.php'],
    ['Realizado','Realizados','check2-circle','realizados.php']
  ];
  function renderBoard() {
    const grouped = group(filtered, r=>r.estado==='Programado'?urgency(r):r.estado);
    late = grouped.get('Atrasado') || [];
    const metrics = $('mt-metrics');
    metrics.hidden = false;
    metrics.innerHTML = lanes.map(([key,title,symbol])=>{
      const count = grouped.get(key)?.length || 0;
      return `<button type="button" class="mt-meter mt-${hue(key)}" data-cmd="lane" data-value="${key}"
        aria-pressed="${focusLane===key}" ${!count && key!==focusLane?'disabled':''}>
        ${icon(symbol)}<span>${title}</span><strong>${number(count)}</strong>
      </button>`;
    }).join('');
    const active = lanes.filter(([key])=>grouped.has(key) && (!focusLane || key===focusLane));
    if (focusLane) filtered = grouped.get(focusLane) || [];
    const controls = (focusLane?button('lane','Ver todos','grid'):'') +
      (late.length ? button('late','Detalle de atrasos','clock-history') : '');
    results.innerHTML = summary(controls) + (active.length ?
      `<div class="mt-board ${active.length===1?'mt-single':''}" style="--lanes:${active.length}">${active.map(([key,title,symbol,url])=>{
        const list = grouped.get(key);
        if (key==='En proceso'||key==='Realizado') list.sort((a,b)=>String(b.cuando).localeCompare(String(a.cuando)));
        const link = new URL(url,document.baseURI);
        if ($('mt-bus').value) link.searchParams.set('bus',$('mt-bus').value);
        if ($('mt-search').value) link.searchParams.set('q',$('mt-search').value);
        return `<section class="mt-lane mt-${hue(key)}">
          <h2>${icon(symbol)}${title}<a href="${esc(link.href)}" aria-label="Abrir lista de ${title.toLowerCase()}">Ver lista ${icon('arrow-up-right')}</a></h2>
          ${boardStack(key,list,link.href)}
        </section>`;
      }).join('')}</div>` : empty());
  }
  function daySchedule(list) {
    const activity = r => `<button type="button" class="mt-calendar-job mt-${hue(r.estado)}"
        data-cmd="detail" data-value="${+r.id}" title="${esc(r.estado+' · '+r.nombre)}">
        <span>${esc(r.estado)}</span>${esc(r.nombre)}</button>`;
    return [...byUnit(list)].map(([bus,items])=>`<section class="mt-calendar-bus">
      <div>${icon('bus-front')}<strong>${esc(busName(bus))}</strong><span>${items.length}</span></div>
      ${byOrder(items).map(rows=>{
        const body = rows.map(activity).join('');
        return rows[0].grupo ?
          `<details><summary>${esc(codeOf(rows[0]))} · ${rows.length}</summary>${body}</details>` : body;
      }).join('')}</section>`).join('');
  }
  function renderCalendar() {
    const month = $('mt-month').value || today.slice(0,7);
    const [year,m] = month.split('-').map(Number);
    const first = new Date(year,m-1,1);
    const gap = (first.getDay()+6)%7, n = new Date(year,m,0).getDate();
    const slots = group(filtered, r=>day(r.fecha));
    const blank = '<div class="mt-void"></div>';
    let cells = blank.repeat(gap);
    for (let i=1;i<=n;i++) {
      const iso = month+'-'+String(i).padStart(2,'0');
      const list = slots.get(iso) || [];
      const label = [...group(list,r=>r.estado)].map(([s,a])=>
        `<span class="mt-tag mt-${hue(s)}">${a.length} <span>${esc(s)}</span></span>`).join('');
      cells += `<div class="mt-day ${iso===today?'mt-today':''}">
        <button type="button" class="mt-day-open" data-cmd="day" data-value="${iso}"
          aria-label="${date(iso)}, ${jobs(list.length)}" ${list.length?'':'disabled'}>
          <b>${i}</b>${iso===today?'<small>Hoy</small>':''}
          ${list.length?`<span class="mt-day-count">${list.length} ${icon('arrow-up-right')}</span><span class="mt-day-badges">${label}</span>`:''}
        </button>
        ${list.length?`<div class="mt-agenda">${daySchedule(list)}</div>`:''}</div>`;
    }
    cells += blank.repeat((7-(gap+n)%7)%7);
    const title = first.toLocaleDateString('es-PE',{month:'long',year:'numeric'});
    results.innerHTML = `<div class="mt-monthbar">
      <h2>${icon('calendar3')}${esc(title.charAt(0).toUpperCase()+title.slice(1))}<small>${quantity(filtered.length,'trabajo','trabajos')}</small></h2>
      <div class="mt-actions">${button('prevMonth','Anterior','chevron-left')}${button('today','Hoy')}${button('nextMonth','Siguiente','chevron-right')}</div>
      </div><div class="mt-calendar">${['Lun','Mar','Mié','Jue','Vie','Sáb','Dom'].map(d=>`<strong>${d}</strong>`).join('')}${cells}</div>`;
  }
  function scopeText(a) {
    return a.ambito === 'Todos los buses' ? a.ambito : a.buses.map(busName).join(', ') || 'Revisar unidades';
  }

  function renderCatalog(list) {
    return table(['Actividad','Criticidad','Intervalo','Unidades',can('actividades')?'Acción':''], list.map(a=>{
      const interval = (+a.dias ? fact('calendar3',quantity(a.dias,'día','días')):'') + (+a.km ? fact('speedometer2',km(a.km)):'');
      return `<tr><td><div class="mt-activity">${icon('wrench-adjustable')}<div><strong>${esc(a.nombre)}</strong>
        ${a.descripcion?`<small>${esc(a.descripcion)}</small>`:''}</div></div></td>
        <td>${badge(a.nivel)}</td><td><div class="mt-facts">${interval}</div></td>
        <td>${fact('bus-front',scopeText(a))}</td><td>${can('actividades') ? editButton('activity',a) : ''}</td></tr>`;
    }).join(''));
  }
  const selectBox = r => `<input type="checkbox" data-pick="${+r.id}" aria-label="Seleccionar trabajo ${+r.id}" ${selected.has(+r.id)?'checked':''}>`;
  function batch(title,meta,count,content,action='') {
    return `<section class="mt-batch ${service?'mt-service':''}">
      <div class="mt-batch-title"><button type="button" class="mt-fold" data-cmd="fold" aria-expanded="true">
        ${icon('chevron-down')}${title}<span class="mt-amount">${count}</span></button>
        ${meta}${action}</div><div class="mt-batch-body">${content}</div></section>`;
  }
  function serviceStats() {
    const labels = pending ? ['Para hoy','Atrasados','Próximos 7 días'] : ['Menos de 24 h','De 1 a 7 días','Más de 7 días'];
    const totals=[0,0,0,0];
    for (const r of filtered) {
      if (pending) {
        const days = dayDiff(r.fecha);
        if (days===0) totals[0]++;
        else if (days>0) totals[1]++;
        else if (days>=-7) totals[2]++;
        else totals[3]++;
      } else {
        const value=workshop?r.inicio:r.fin;
        const hours=value ? (now-timeInLima(value))/3600000 : NaN;
        totals[!Number.isFinite(hours)||hours<0?3:hours<24?0:hours<=168?1:2]++;
      }
    }
    if (totals[3]) labels.push('Otras fechas');
    const tones=pending ? ['blue','red','purple','amber'] : ['green','blue','amber','red'];
    return `<div class="mt-stats">${labels.map((label,i)=>
      `<span class="mt-tag mt-${tones[i]}">${label} <strong>${number(totals[i])}</strong></span>`).join('')}</div>`;
  }
  function groupActions(items) {
    if (!selectable) return '';
    const ids = items.map(r=>r.id).join(',');
    const label = $('mt-search').value.trim() || $('mt-from').value || $('mt-to').value || $('mt-due')?.value
      ? 'Seleccionar visibles' : pending ? 'Seleccionar todo' : items[0].grupo ? 'Seleccionar correlativo' : 'Seleccionar grupo';
    const scope=busName(items[0].bus)+(pending?'':' · '+codeOf(items[0]));
    return `<div class="mt-actions" role="group" aria-label="${esc(scope)}">${button('group',label,'check2-all','',ids)}
      ${button('ungroup','Limpiar','x-circle','',ids)}</div>`;
  }
  function taskRow(r) {
    const moment = pending ? r.fecha : workshop ? r.inicio : r.fin;
    const reading = pending ? r.km : workshop ? r.entrada : r.salida;
    const delay = pending ? dayDiff(r.fecha) : 0;
    const age = delay>0 ? quantity(delay,'día','días')+' de atraso' : pending ? '' : elapsed(r);
    const person = r.responsable && r.responsable!==r.encargado ? r.responsable : '';
    const obs = r.observacion && r.observacion!==r.observacionInicial ? r.observacion : '';
    return `<li class="mt-task">
      ${selectable?selectBox(r):''}
      <div class="mt-task-body">
        <div>${detailLink(r)}<span class="mt-task-id">#${+r.id}</span></div>
        ${person||obs?`<div class="mt-facts">${person?fact('person',person):''}${obs?fact('chat-left-text',obs):''}</div>`:''}
      </div>
      <div class="mt-task-time">${fact('calendar3',(pending?'Programado':workshop?'Inicio':'Cierre')+' · '+date(moment))}
        ${age?`<small class="${delay>0?'mt-delay':''}">${esc(age)}</small>`:''}</div>
      ${fact('speedometer2',km(reading))}
    </li>`;
  }
  function orderBlock(items) {
    const first=items[0];
    const info = (first.fechaGrupo?fact('calendar3',date(first.fechaGrupo)):'')+
      (first.encargado?fact('person',first.encargado):'')+
      (first.observacionInicial?fact('chat-left-text',first.observacionInicial):'');
    return `<section class="mt-order">
      <div class="mt-order-head">
        <button type="button" class="mt-fold" data-cmd="order" aria-expanded="true">
          ${icon('chevron-down')}${icon('clipboard2-check')}${esc(codeOf(first))}
          <span class="mt-amount">${jobs(items.length)}</span></button>
        ${noteLink(first)}${groupActions(items)}
        ${info?`<div class="mt-facts">${info}</div>`:''}
      </div>
      <ul class="mt-tasks">${items.map(taskRow).join('')}</ul>
    </section>`;
  }
  function serviceUnit(bus,items) {
    if (pending) {
      const parts=group(items,urgency);
      const rows=['Hoy','Atrasado','Próximo'].filter(key=>parts.has(key)).map(key=>{
        const label={Hoy:'Para hoy',Atrasado:'Atrasados',Próximo:'Próximos'}[key];
        const tasks=parts.get(key);
        return `<section class="mt-due-group mt-${hue(key)}">
          <h3>${label} · ${tasks.length}</h3><ul class="mt-tasks">${tasks.map(taskRow).join('')}</ul></section>`;
      }).join('');
      return batch(unit(bus),'',jobs(items.length),rows,groupActions(items));
    }
    const orders=byOrder(items);
    const count=orders.filter(rows=>rows[0].grupo).length;
    return batch(unit(bus),'',jobs(items.length)+' · '+quantity(count,'correlativo','correlativos'),orders.map(orderBlock).join(''));
  }
  function renderJobs(list) {
    if (page==='programacion') return table(['Unidad','Actividad','Fecha programada','Kilometraje','Estado',can('programar')?'Acción':''],list.map(r=>
      `<tr><td>${unit(r.bus)}</td><td>${detailLink(r)}</td><td>${fact('calendar3',date(r.fecha))}</td><td>${km(r.km)}</td>
        <td>${badge(r.estado)}${r.estado==='Programado' && r.fecha<today?'<small class="mt-delay">Atrasado</small>':''}</td>
        <td>${can('programar') && r.estado==='Programado' ? editButton('schedule',r):''}</td></tr>`).join(''));
    return [...byUnit(list)].map(([bus,items])=>serviceUnit(bus,items)).join('');
  }
  function renderHistory(list) {
    const byDate = page==='historial_fecha';
    return [...group(list,r=>byDate ? day(r.cuando) : r.bus)].map(([key,items])=>{
      const body = `<ol class="mt-timeline">${items.map(r=>`<li class="mt-${hue(r.estado)}">
        <time>${date(r.cuando)}</time>${badge(r.estado)}
        <div>${detailLink(r)}<div class="mt-facts">
          ${byDate?fact('bus-front',busName(r.bus)):''}${r.codigo?fact('hash',r.codigo):''}${r.responsable?fact('person',r.responsable):''}
        </div></div>
        <span>${km(r.lectura)}</span><span>${esc(r.observacion || '—')}</span></li>`).join('')}</ol>`;
      return batch(byDate?fact('calendar3',date(key)):unit(key),'',quantity(items.length,'evento','eventos'),body);
    }).join('');
  }
  function selectionBar() {
    const bar = $('mt-selection');
    results.querySelectorAll('[data-cmd="ungroup"]').forEach(el=>{
      el.disabled = !el.dataset.value.split(',').some(id=>selected.has(+id));
    });
    bar.hidden = selected.size===0;
    if (!selected.size) return;
    const first = selected.values().next().value;
    bar.innerHTML = `<strong>${quantity(selected.size,'seleccionado','seleccionados')} · ${esc(busName(first.bus))}
      ${workshop?' · '+esc(codeOf(first)):''}</strong>` + button('review','Ver selección','list-check') +
      button('clear','Quitar selección','x-lg') + (pending && can('anular') ? button('anular','Anular','x-circle','mt-danger') : '') +
      (pending && can('proceso') ? button('iniciar','Iniciar trabajo','play-circle','mt-primary') : '') +
      (workshop && can('finalizar') ? button('finalizar','Cerrar trabajo','check-circle','mt-primary') : '');
  }
  function select(ids, on) {
    const first = selected.values().next().value;
    const chosen = ids.map(id=>lookup.get(String(id)));
    if (on && first && chosen.some(r=>+r.bus!==+first.bus || (workshop && r.grupo!==first.grupo))) {
      open('Revisa la selección',pending?'Selecciona trabajos de una sola unidad.':'Selecciona trabajos de una sola unidad y del mismo correlativo.');
    } else {
      for (const r of chosen) on ? selected.set(+r.id,r) : selected.delete(+r.id);
    }
    results.querySelectorAll('[data-pick]').forEach(el=>{el.checked = selected.has(+el.dataset.pick);});
    selectionBar();
  }
  // El límite es orientativo. Una unidad (o fecha de historial) nunca se divide.
  function groupedPages(list,key,limit) {
    const pages=[];
    let current=[];
    for (const items of group(list,key).values()) {
      if (current.length && current.length+items.length>limit) {
        pages.push(current);
        current=[];
      }
      for (const item of items) current.push(item);
    }
    if (current.length) pages.push(current);
    return pages;
  }
  function render(reset=true) {
    if (reset) { selected.clear(); pageNum=1; }
    filterRows();
    if (board) return renderBoard();
    if (calendar) return renderCalendar();
    const count = filtered.length;
    const grouped = hist || service;
    const groups = grouped ? groupedPages(filtered, r=>page==='historial_fecha'?day(r.cuando):String(r.bus),pageSize) : [];
    const pages = grouped ? groups.length : Math.ceil(count/pageSize);
    const list = grouped ? groups[pageNum-1] : filtered.slice((pageNum-1)*pageSize,pageNum*pageSize);
    const toggle = grouped && count ? button('foldAll','Contraer grupos','arrows-collapse') : '';
    const pager = pages>1 ? `${pageNum>1?button('prev','Anterior','chevron-left'):''} ${pageNum} de ${pages} ${pageNum<pages?button('next','Siguiente','chevron-right'):''}` : '';
    results.innerHTML = (service ? serviceStats() : '') + summary(toggle+pager) +
      (!count ? empty() : catalog ? renderCatalog(list) : hist ? renderHistory(list) : renderJobs(list));
    if (selectable) selectionBar();
    // En pantallas pequeñas cada registro se lee con sus propios encabezados.
    results.querySelectorAll('.mt-table').forEach(grid=>{
      const labels = Array.from(grid.tHead.rows[0].cells,cell=>cell.textContent);
      for (const row of grid.tBodies[0].rows) {
        for (const cell of row.cells) cell.dataset.label = labels[cell.cellIndex];
      }
    });
  }
  const input = (key,value='',attrs='') => `<input name="${key}" value="${esc(value)}" ${attrs}>`;
  const numInput = (key,value=0,min=0) => input(key,value,`type="number" min="${min}" max="2147483647" step="1" required`);
  const textArea = (key,value='') => `<textarea rows="3" name="${key}" maxlength="4000">${esc(value)}</textarea>`;
  function form(title,body,action,label,extra={}) {
    const submitIcon = {iniciar:'play-circle',finalizar:'check-circle',anular:'x-circle'}[action] || 'check-lg';
    open(title,`<form id="mt-form"><div class="mt-grid">${body}</div>
      <p role="alert" id="mt-feedback"></p><div class="mt-actions">${button('close','Cancelar')}
      <button class="mt-btn ${action==='anular'?'mt-danger':'mt-primary'}" type="submit">${icon(submitIcon)}${esc(label)}</button></div></form>`);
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
      case 'lane':
        focusLane = focusLane===value ? '' : value;
        render();
        $('mt-metrics').querySelector('[data-value="'+value+'"]')?.focus({preventScroll:true});
        break;
      case 'order': {
        const collapse=target.getAttribute('aria-expanded')==='true';
        target.setAttribute('aria-expanded',String(!collapse));
        target.closest('.mt-order').querySelector('.mt-tasks').hidden=collapse;
        break;
      }
      case 'fold': case 'foldAll': {
        const groups = cmd==='fold' ? [target.closest('.mt-batch')] : results.querySelectorAll('.mt-batch');
        const collapse = cmd==='fold' ? target.getAttribute('aria-expanded')==='true' :
          !!results.querySelector('[data-cmd="fold"][aria-expanded="true"]');
        for (const section of groups) {
          section.querySelector('.mt-fold').setAttribute('aria-expanded',String(!collapse));
          section.querySelector('.mt-batch-body').hidden = collapse;
          if (cmd==='foldAll') section.querySelectorAll('.mt-order').forEach(order=>{
            order.querySelector('.mt-fold').setAttribute('aria-expanded',String(!collapse));
            order.querySelector('.mt-tasks').hidden=collapse;
          });
        }
        const anyOpen = results.querySelector('[data-cmd="fold"][aria-expanded="true"]');
        results.querySelector('[data-cmd="foldAll"]').innerHTML = anyOpen ?
          icon('arrows-collapse')+'Contraer grupos' : icon('arrows-expand')+'Expandir grupos';
        break;
      }
      case 'today': $('mt-month').value=today.slice(0,7); render(); break;
      case 'close': dialog.close(); break;
      case 'detail': detail(row); break;
      case 'late': open('Mantenimientos atrasados',cards(late),late.length ? button('latePdf','Descargar PDF','file-earmark-pdf'):''); break;
      case 'day':
        dayRows = filtered.filter(r=>day(r.fecha)===value);
        open('Programados para '+date(value),cards(dayRows,true),button('dayPdf','Descargar PDF','file-earmark-pdf')); break;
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
      case 'group': case 'ungroup': select(value.split(',').map(Number),cmd==='group'); break;
      case 'review': open('Trabajos seleccionados',cards([...selected.values()].map(base))); break;
      case 'clear': select([...selected.keys()],false); break;
      case 'reload': location.reload(); break;
      case 'reset':
        focusLane = '';
        filters.querySelectorAll('input,select').forEach(node=>{
          if (node.type==='checkbox') node.checked=true;
          else node.value=node.type==='month'?today.slice(0,7):'';
        });
        render(); break;
    }
  });
  dialog.addEventListener('cancel',e=>{if (sending) e.preventDefault();});
  filters.addEventListener('input',e=>{
    if (e.target.id==='mt-due') focusLane='';
    if (e.target.id==='mt-all-states') stateChecks.forEach(el=>{el.checked=e.target.checked;});
    render();
  });
  results.addEventListener('change',e=>{
    if (e.target.dataset.pick) select([+e.target.dataset.pick],e.target.checked);
  });
  render();
  const currentTab = document.querySelector('.mt-tabs [aria-current]');
  if (currentTab) {
    const tabs = currentTab.parentElement;
    tabs.scrollLeft = currentTab.offsetLeft - tabs.offsetLeft - (tabs.clientWidth-currentTab.offsetWidth)/2;
  }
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
