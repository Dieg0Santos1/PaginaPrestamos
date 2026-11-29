const yapeForm = document.querySelector('[data-yape-upload]');

if (yapeForm) {
  const file = yapeForm.elements.namedItem('captura');
  const amount = yapeForm.elements.namedItem('monto');
  const loan = yapeForm.elements.namedItem('prestamo');
  const status = yapeForm.querySelector('[data-yape-status]');
  const submitButton = yapeForm.querySelector('button[type="submit"]');
  let submitting = false;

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
    status.textContent = 'Analizando la captura y registrando el abono si los datos son correctos. Espera un momento…';
    submitButton.disabled = true;
  });
}
