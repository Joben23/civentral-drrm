(() => {
  const form = document.querySelector('[data-report-export]');
  if (!form) return;

  const status = form.querySelector('[data-export-status]');
  const buttons = [...form.querySelectorAll('[data-export-format]')];
  const mimeTypes = {
    pdf: 'application/pdf',
    xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  };
  const failure = 'The operational report could not be exported. Try again.';

  async function download(button) {
    if (!form.reportValidity()) return;

    const format = button.dataset.exportFormat;
    const url = new URL(form.dataset.reportExport, window.location.href);
    url.search = new URLSearchParams(new FormData(form)).toString();
    url.searchParams.set('format', format);
    buttons.forEach(control => { control.disabled = true; });
    status.textContent = 'Generating report…';
    status.hidden = false;

    try {
      const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
      if (!response.ok) {
        const error = await response.json().catch(() => null);
        status.textContent = typeof error?.message === 'string' ? error.message : failure;
        return;
      }
      const type = response.headers.get('Content-Type')?.split(';')[0];
      const disposition = response.headers.get('Content-Disposition') ?? '';
      const filename = /^attachment; filename="(drrm-operational-report-\d{4}-\d{2}(?:-\d{2}-to-\d{4}-\d{2}-\d{2})?\.(?:pdf|xlsx))"$/.exec(disposition)?.[1];
      if (type !== mimeTypes[format] || !filename?.endsWith('.' + format)) {
        throw new Error(failure);
      }

      const downloadUrl = URL.createObjectURL(await response.blob());
      const link = document.createElement('a');
      link.href = downloadUrl;
      link.download = filename;
      document.body.appendChild(link);
      try {
        link.click();
        status.textContent = 'Download started.';
      } finally {
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(downloadUrl), 1000);
      }
    } catch {
      status.textContent = failure;
    } finally {
      buttons.forEach(control => { control.disabled = false; });
    }
  }

  buttons.forEach(button => {
    button.addEventListener('click', () => { void download(button); });
  });
})();
