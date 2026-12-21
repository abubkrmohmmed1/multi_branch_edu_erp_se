'use strict';

document.querySelectorAll('[data-portal-form]').forEach((form) => {
  const row = form.closest('[data-recipient]');
  const feedback = row.querySelector('[data-feedback]');
  const invite = row.querySelector('[data-invite]');
  const url = row.querySelector('[data-url]');
  const share = row.querySelector('[data-share]');
  const buttons = [...form.querySelectorAll('button[type="submit"]')];
  const confirmation = form.querySelector('[name="confirmed"]');
  let submit = false;
  share.hidden = !navigator.share;
  share.addEventListener('click', async () => {
    if (url.value) {
      try { await navigator.share({text: url.value}); }
      catch (e) { if (e.name !== 'AbortError') feedback.textContent = 'تعذّرت المشاركة. انسخ الرابط وأرسله بنفسك.'; }
    }
  });
  row.querySelector('[data-copy]').addEventListener('click', async () => {
    if (!url.value) return;
    try {
      await navigator.clipboard.writeText(url.value);
      feedback.textContent = 'تم نسخ الرابط.';
    } catch {
      url.focus();
      url.select();
      feedback.textContent = 'الرابط محدد. انسخه من الحقل.';
    }
  });
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const action = event.submitter?.value;
    if (submit || !action) return;
    const data = new FormData(form);
    data.set('action', action);
    submit = true;
    buttons.forEach((button) => { button.disabled = true; });
    feedback.textContent = 'لحظة…';
    try {
      const res = await fetch(form.action, {method: 'POST', body: data, headers: {Accept: 'application/json'}});
      const result = await res.json();
      if (!res.ok) throw new Error(result.message || 'تعذّر حفظ الإجراء.');
      if (result.activation_url) {
        url.value = result.activation_url;
        row.querySelector('[data-status]').textContent = 'في انتظار التفعيل';
        event.submitter.textContent = 'توليد رابط بديل';
        if (!form.querySelector('[value="cancel"]')) {
          const cancel = document.createElement('button');
          cancel.className = 'btn btn-outline';
          cancel.type = 'submit';
          cancel.value = 'cancel';
          cancel.textContent = 'إلغاء الرابط';
          form.querySelector('.portal-actions').append(cancel);
          buttons.push(cancel);
        }
        confirmation.checked = false;
        invite.hidden = false;
        feedback.textContent = 'الرابط جاهز. ما اتبعت لأي زول.';
      } else {
        window.location.reload();
      }
    } catch (e) {
      feedback.textContent = e instanceof SyntaxError ? 'تعذّر حفظ الإجراء. افتح الصفحة من جديد.' : e.message;
    } finally {
      submit = false;
      buttons.forEach((button) => { button.disabled = false; });
    }
  });
});
