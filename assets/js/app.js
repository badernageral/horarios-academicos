/* SGA – Main JS */

document.addEventListener('DOMContentLoaded', function () {
  // ── Auto-dismiss flash alerts ─────────────────────────────────
  document.querySelectorAll('.alert.fade.show').forEach(function (el) {
    setTimeout(function () {
      const bsAlert = bootstrap.Alert.getInstance(el) || new bootstrap.Alert(el);
      bsAlert.close();
    }, 5000);
  });

  // ── Initialize all Bootstrap tooltips ─────────────────────────
  document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
    new bootstrap.Tooltip(el);
  });


  // ── Recolher/expandir menu lateral (persiste em localStorage) ──
  const sidebarToggle = document.getElementById('sidebarToggle');
  if (sidebarToggle) {
    const atualizarTitulo = function () {
      const recolhido = document.documentElement.classList.contains('sidebar-collapsed');
      sidebarToggle.title = recolhido ? 'Expandir menu' : 'Recolher menu';
    };
    atualizarTitulo();
    sidebarToggle.addEventListener('click', function () {
      const recolhido = document.documentElement.classList.toggle('sidebar-collapsed');
      localStorage.setItem('sgaSidebarCollapsed', recolhido ? '1' : '0');
      atualizarTitulo();
    });
  }

  // ── Loading state on generation form ──────────────────────────
  const gerarForm = document.querySelector('#modalGerar form');
  if (gerarForm) {
    gerarForm.addEventListener('submit', function () {
      const btn = gerarForm.querySelector('[type="submit"]');
      if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Gerando...';
      }
    });
  }
});

// O item ativo do menu é marcado no servidor (layouts/header.php). Havia aqui
// uma marcação por JS (path.startsWith(href)) que, com BASE_PATH, acendia o
// Painel em toda tela: o href dele ("/horarios-academicos/") é prefixo de tudo.

// ── Linha clicável: <tr data-href="URL"> abre a URL (padrão dos CRUDs) ──
// Uso: nas listagens, a linha recebe data-href com a MESMA URL do botão de
// editar. Links, botões e formulários da linha (editar, remover) mantêm o
// próprio comportamento; com texto selecionado não navega (para copiar);
// Ctrl/⌘+clique ou botão do meio abrem em nova aba. Delegado no document,
// então vale também para linhas inseridas depois por JS.
(function () {
  const INTERATIVOS = 'a, button, form, input, select, textarea, label, [data-bs-toggle]';
  function abrir(e) {
    const tr = e.target.closest('tr[data-href]');
    if (!tr || e.target.closest(INTERATIVOS)) return;
    if (e.type === 'click' && e.button !== 0) return;
    if (e.type === 'auxclick' && e.button !== 1) return;
    if (String(window.getSelection() || '') !== '') return;
    if (e.ctrlKey || e.metaKey || e.type === 'auxclick') window.open(tr.dataset.href, '_blank');
    else window.location.href = tr.dataset.href;
  }
  document.addEventListener('click', abrir);
  document.addEventListener('auxclick', abrir);
  document.querySelectorAll('tr[data-href]:not([title])').forEach(function (tr) {
    tr.title = 'Clique para editar';
  });
})();

// ── Confirmação por frase digitada: <form data-confirmar-frase="REGERAR"> ──
// Para ações que destroem trabalho (regerar a grade). O envio só acontece
// depois que a frase é digitada; ela vai junto como `confirmacao`, e o
// servidor confere de novo. data-confirmar-msg = o que será perdido.
(function () {
  let modal = null, el = null, formAtual = null;

  function montar() {
    el = document.createElement('div');
    el.className = 'modal fade';
    el.tabIndex = -1;
    el.innerHTML =
      '<div class="modal-dialog"><div class="modal-content">' +
      '<div class="modal-header bg-danger text-white">' +
      '<h5 class="modal-title"><i class="bi bi-exclamation-triangle me-2"></i>Confirmar</h5>' +
      '<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>' +
      '<div class="modal-body"><p class="js-msg mb-3"></p>' +
      '<label class="form-label">Para continuar, digite <strong class="js-frase"></strong>:</label>' +
      '<input type="text" class="form-control js-input" autocomplete="off" spellcheck="false"></div>' +
      '<div class="modal-footer">' +
      '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>' +
      '<button type="button" class="btn btn-danger js-ok" disabled>Confirmar</button></div>' +
      '</div></div>';
    document.body.appendChild(el);
    modal = new bootstrap.Modal(el);
    const input = el.querySelector('.js-input'), ok = el.querySelector('.js-ok');
    const confere = () => input.value.trim().toUpperCase() === formAtual.dataset.confirmarFrase.toUpperCase();
    input.addEventListener('input', () => { ok.disabled = !confere(); });
    input.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); if (confere()) ok.click(); } });
    el.addEventListener('shown.bs.modal', () => input.focus());
    ok.addEventListener('click', function () {
      if (!confere()) return;
      let h = formAtual.querySelector('input[name="confirmacao"]');
      if (!h) {
        h = document.createElement('input');
        h.type = 'hidden'; h.name = 'confirmacao';
        formAtual.appendChild(h);
      }
      h.value = input.value.trim();
      ok.disabled = true;
      ok.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Aguarde...';
      // submit() não dispara o evento de novo, então não reabre a janela
      formAtual.submit();
    });
  }

  document.addEventListener('submit', function (e) {
    const form = e.target;
    if (!form.matches || !form.matches('form[data-confirmar-frase]')) return;
    e.preventDefault();
    if (!el) montar();
    formAtual = form;
    el.querySelector('.js-msg').textContent = form.dataset.confirmarMsg || 'Esta ação não pode ser desfeita.';
    el.querySelector('.js-frase').textContent = form.dataset.confirmarFrase;
    el.querySelector('.js-input').value = '';
    const ok = el.querySelector('.js-ok');
    ok.disabled = true;
    ok.textContent = 'Confirmar';
    modal.show();
  }, true);
})();
