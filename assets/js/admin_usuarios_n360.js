(() => {
    const modal = document.getElementById('users-dialog');
    const form = modal.querySelector('form');
    const cancel = form.querySelector('[type="button"]');
    const submit = form.querySelector('[type="submit"]');
    const error = form.querySelector('.users-error');
    const notice = document.getElementById('users-notice');
    let trigger;

    document.querySelector('.users-table').addEventListener('click', event => {
        const button = event.target.closest('.users-action');
        if (!button) return;
        trigger = button;
        const block = button.dataset.blocked === '0';
        form.elements.id_usuario.value = button.dataset.id;
        form.elements.accion.value = block ? 'bloquear' : 'desbloquear';
        modal.dataset.action = form.elements.accion.value;
        submit.textContent = block ? 'Bloquear' : 'Desbloquear';
        form.querySelector('h2').textContent = submit.textContent + ' acceso web';
        form.querySelector('#users-detail').textContent = button.dataset.user + (block
            ? ' perderá el acceso en todos sus dispositivos al realizar la siguiente solicitud. Sus permisos se conservarán.'
            : ' podrá volver a iniciar sesión con sus permisos actuales. Las sesiones anteriores seguirán cerradas.');
        error.textContent = '';
        notice.textContent = '';
        modal.showModal();
    });
    cancel.addEventListener('click', () => modal.close());
    modal.addEventListener('cancel', event => {
        if (submit.disabled) event.preventDefault();
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (submit.disabled || !trigger) return;
        submit.disabled = cancel.disabled = true;
        error.textContent = '';
        try {
            const response = await fetch(form.action, {
                method: 'POST', body: new FormData(form), headers: {Accept: 'application/json'}
            });
            if (response.redirected || response.status === 401) {
                window.location.reload();
                return;
            }
            const result = await response.json();
            if (!response.ok || !result.ok) {
                error.textContent = result.message || 'No se pudo confirmar el cambio.';
                return;
            }
            const blocked = form.elements.accion.value === 'bloquear';
            const state = trigger.closest('tr').querySelector('.users-state');
            state.dataset.blocked = trigger.dataset.blocked = blocked ? '1' : '0';
            state.textContent = blocked ? 'Bloqueado' : 'Habilitado';
            trigger.querySelector('i').className = blocked ? 'bi bi-unlock' : 'bi bi-lock';
            trigger.querySelector('span').textContent = blocked ? 'Desbloquear' : 'Bloquear';
            notice.textContent = trigger.dataset.user + ' · ' + result.message;
            modal.close();
        } catch {
            error.textContent = 'No se pudo verificar el resultado. Recarga la página antes de volver a intentarlo.';
        } finally {
            submit.disabled = cancel.disabled = false;
        }
    });
})();
