const yapeForm = document.querySelector('[data-yape-upload]');
const captureDialog = document.querySelector('[data-capture-dialog]');
if (captureDialog && typeof captureDialog.showModal === 'function') {
  const captureImage = captureDialog.querySelector('[data-capture-image]');
  document.querySelectorAll('[data-capture-preview]').forEach((link) => {
    link.addEventListener('click', (event) => {
      event.preventDefault();
      captureImage.src = link.href;
      captureDialog.showModal();
    });
  });
  captureDialog.querySelector('[data-capture-close]').addEventListener('click', () => captureDialog.close());
  captureDialog.addEventListener('close', () => captureImage.removeAttribute('src'));
}
const refinanceLoan = document.querySelector('[data-refinance-loan]');
const refinanceAmount = document.querySelector('[data-refinance-amount]');
const refinanceResult = document.querySelector('[data-refinance-result]');
if (refinanceLoan && refinanceAmount && refinanceResult) {
  const money = (cents) => 'S/ ' + (cents / 100).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const updateEstimate = () => {
    const balance = Number(refinanceLoan.selectedOptions[0]?.dataset.balance || 0);
    const amount = Math.round(Number(refinanceAmount.value) * 100);
    refinanceAmount.min = ((balance + 1) / 100).toFixed(2);
    refinanceResult.textContent = !refinanceAmount.value
      ? 'Indica el nuevo monto para ver la diferencia a recibir.'
      : amount > balance
        ? `Se descontarán ${money(balance)} y recibirías ${money(amount - balance)}. Sujeto a aprobación.`
        : `El monto debe ser mayor al saldo pendiente de ${money(balance)}.`;
  };
  refinanceLoan.addEventListener('change', updateEstimate);
  refinanceAmount.addEventListener('input', updateEstimate);
  updateEstimate();
}

const clientSidebar = document.querySelector('[data-client-sidebar]');
const sidebarToggle = document.querySelector('[data-sidebar-toggle]');
const sidebarOverlay = document.querySelector('[data-sidebar-overlay]');

if (clientSidebar && sidebarToggle && sidebarOverlay) {
  const mobileScreen = window.matchMedia('(max-width: 900px)');

  const updateSidebar = () => {
    const open = mobileScreen.matches
      ? document.body.classList.contains('sidebar-open')
      : !document.body.classList.contains('sidebar-collapsed');
    sidebarToggle.setAttribute('aria-expanded', String(open));
    sidebarOverlay.hidden = !mobileScreen.matches || !open;
  };

  const closeMobileSidebar = () => {
    document.body.classList.remove('sidebar-open');
    updateSidebar();
  };

  sidebarToggle.addEventListener('click', () => {
    document.body.classList.toggle(mobileScreen.matches ? 'sidebar-open' : 'sidebar-collapsed');
    updateSidebar();
  });
  sidebarOverlay.addEventListener('click', closeMobileSidebar);
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && mobileScreen.matches) closeMobileSidebar();
  });
  mobileScreen.addEventListener('change', () => {
    document.body.classList.remove('sidebar-open');
    updateSidebar();
  });
  updateSidebar();
}

if (yapeForm) {
  const file = yapeForm.elements.namedItem('captura');
  const amount = yapeForm.elements.namedItem('monto');
  const loan = yapeForm.elements.namedItem('prestamo');
  const status = yapeForm.querySelector('[data-yape-status]');
  const submitButton = yapeForm.querySelector('button[type="submit"]');
  let submitting = false;
  const renewalHint = yapeForm.querySelector('[data-renewal-hint]');
  const updatePaymentKind = () => {
    const selected = loan.selectedOptions[0];
    const interest = Number(selected?.dataset.interest || 0);
    const wasReadOnly = amount.readOnly;
    amount.readOnly = interest > 0;
    if (interest > 0) amount.value = (interest / 100).toFixed(2);
    else if (wasReadOnly) amount.value = '';
    if (renewalHint) {
      renewalHint.hidden = interest <= 0;
      renewalHint.textContent = interest > 0 && selected.dataset.extension === '1'
        ? 'Se registrará solo el interés de una semana, sin reducir el capital ni el saldo pendiente. Al aprobar el comprobante, las cuotas pendientes se desplazarán siete días desde sus vencimientos actuales. No registres este pago otra vez.'
        : interest > 0
        ? `Se registrará solo el interés y se conservará el capital. Al aprobar el comprobante, el nuevo vencimiento será ${selected.dataset.period === 'week' ? 'siete días' : 'un mes'} después de la fecha del pago. No registres este mismo pago otra vez.`
        : '';
    }
  };
  loan.addEventListener('change', updatePaymentKind);
  updatePaymentKind();

  const submitWhenReady = () => {
    if (submitting || !file.files?.length) return;
    if (!yapeForm.checkValidity()) {
      status.textContent = 'Completa el préstamo y el monto para analizar la captura automáticamente.';
      return;
    }
    yapeForm.requestSubmit(submitButton);
  };

  file.addEventListener('change', submitWhenReady);
  amount.addEventListener('change', submitWhenReady);
  loan.addEventListener('change', submitWhenReady);
  yapeForm.addEventListener('submit', (event) => {
    if (submitting) {
      event.preventDefault();
      return;
    }
    submitting = true;
    status.textContent = amount.readOnly
      ? 'Analizando la captura para registrar el interés y renovar si los datos son correctos. Espera un momento…'
      : 'Analizando la captura y registrando el abono si los datos son correctos. Espera un momento…';
    submitButton.disabled = true;
  });
}
