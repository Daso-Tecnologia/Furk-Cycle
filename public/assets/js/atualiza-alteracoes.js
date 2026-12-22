(() => {
  const endpoint = '/api/cycle/atualiza/alteracoes.php';
  const $ = (s) => document.querySelector(s);
  const form = $('#atualiza-form');
  const runButton = $('#run-button');
  const applyButton = $('#apply-button');
  const stopButton = $('#stop-button');
  const resumeButton = $('#resume-button');
  const retryButton = $('#retry-button');
  const initial = $('#initial-date');
  const final = $('#final-date');
  const NOMES = { sales: 'Vendas', dynamicstatus: 'Status Dinâmicos', credit: 'Créditos', refund: 'Reembolsos' };
  let pollTimer = null;
  let currentJob = null;

  // Escapa texto antes de inserir no HTML (os dados vêm do servidor, mas nunca confiamos em HTML).
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const br = (s) => (s ? String(s).slice(0, 10).replace(/^(\d{4})-(\d{2})-(\d{2})$/, '$3/$2/$1') : '-');
  const n0 = (v) => Number(v ?? 0).toLocaleString('pt-BR');
  const set = (el, v) => { if (el) el.textContent = v ?? '-'; };

  if (!window.DateField) throw new Error('date-field.js não foi carregado.');
  window.DateField.attach(initial);
  window.DateField.attach(final);

  function showResult(message, type) {
    const box = $('#result');
    box.hidden = false;
    box.className = `panel ${type === 'error' ? 'error' : 'success'}`;
    box.textContent = message;
  }

  // Roteiro destacado quando algo parou ou falhou (vem pronto do servidor: título e passos numerados).
  function renderRoteiro(alertas) {
    const box = $('#roteiroBox');
    const itens = (alertas && alertas.roteiro) || [];
    box.hidden = itens.length === 0;
    if (itens.length === 0) { box.innerHTML = ''; return; }
    const avisos = (alertas.alertas || []).map((a) => `<p class="rec-como">${esc(a)}</p>`).join('');
    box.innerHTML = '<h4>O que fazer agora (roteiro)</h4>' + avisos + itens.map((r, i) =>
      `<div class="rec-item"><p class="rec-titulo">${itens.length > 1 ? `Problema ${i + 1}: ` : ''}${esc(r.titulo)}</p>`
      + `<ol class="rec-passos">${(r.passos || []).map((p) => `<li>${esc(p)}</li>`).join('')}</ol></div>`).join('');
  }

  function renderJob(job, alertas) {
    currentJob = job && job.id ? job : null;
    renderRoteiro(alertas);
    if (!currentJob) {
      set($('#cardEstado'), 'Nenhuma');
      $('#progress').hidden = true; $('#totais-panel').hidden = true; $('#log-panel').hidden = true;
      updateButtons();
      return;
    }
    const j = currentJob;
    set($('#cardEstado'), `${j.estado} · ${j.modo === 'ENSAIO' ? 'só medir' : 'atualizar'}`);
    set($('#cardPeriodo'), `${br(j.de)} a ${br(j.ate)}`);
    set($('#cardProxima'), j.proxima ? `${br(j.proxima.dia)} · ${NOMES[j.proxima.tabela] || j.proxima.tabela}` : '-');
    set($('#cardFeitas'), `${n0(j.ok + j.com_erro)} de ${n0(j.total)}`);
    set($('#cardSinal'), j.heartbeat || '-');
    $('#progress-fill').style.width = `${j.percent ?? 0}%`;
    $('#progress').hidden = false;
    $('#progress-body').textContent = `${j.progresso || '…'} (${j.percent ?? 0}%)` + (j.com_erro ? ` — ${j.com_erro} leitura(s) com erro` : '');

    $('#totais-panel').hidden = false;
    $('#totais-body').innerHTML = (j.totais || []).map((t) =>
      `<tr><td>${esc(NOMES[t.tabela] || t.tabela)}</td><td>${n0(t.feitas)} de ${n0(t.total)}</td><td>${n0(t.api)}</td><td>${n0(t.novos)}</td><td>${n0(t.alterados)}</td><td>${n0(t.iguais)}</td><td>${n0(t.erros)}</td></tr>`).join('');

    const linhas = j.linhas || [];
    $('#log-panel').hidden = linhas.length === 0;
    $('#log-body').innerHTML = linhas.map((l) =>
      `<tr${l.status === 'ERRO' ? ' class="log-erro"' : ''}><td>${esc(br(l.dia))}</td><td>${esc(NOMES[l.tabela] || l.tabela)}</td><td>${esc(l.status)}</td><td>${n0(l.api)}</td><td>${n0(l.novos)}</td><td>${n0(l.alterados)}</td><td>${n0(l.iguais)}</td><td>${l.duracao_s != null ? esc(l.duracao_s) : '-'}</td><td>${esc(l.erro || '')}</td></tr>`).join('');

    updateButtons();
    if (['RUNNING', 'QUEUED', 'STOP_REQUESTED'].includes(j.estado)) startPolling(j.id); else stopPolling();
    if (j.estado === 'COMPLETED') {
      const achou = (j.totais || []).reduce((s, t) => s + Number(t.novos || 0) + Number(t.alterados || 0), 0);
      showResult(j.modo === 'ENSAIO'
        ? `Medição concluída: a Furk trouxe ${n0(achou)} registro(s) novo(s) ou alterado(s) que a base ainda não tem. ${achou > 0 ? 'Clique em «Atualizar o que foi encontrado» para gravar só isso.' : 'Nada a atualizar.'}`
        : `Atualização concluída: ${n0(achou)} registro(s) novo(s) ou alterado(s) gravado(s).`, 'success');
    }
  }

  function updateButtons() {
    const e = currentJob ? currentJob.estado : 'NONE';
    const ativo = ['RUNNING', 'QUEUED', 'STOP_REQUESTED'].includes(e);
    const achou = currentJob && (currentJob.totais || []).reduce((s, t) => s + Number(t.novos || 0) + Number(t.alterados || 0), 0) > 0;
    runButton.disabled = ativo;
    stopButton.disabled = !ativo || e === 'STOP_REQUESTED';
    resumeButton.disabled = !['PAUSED', 'ERROR', 'STOP_REQUESTED'].includes(e);
    retryButton.disabled = ativo || !(currentJob && currentJob.com_erro > 0);
    applyButton.disabled = !(currentJob && currentJob.modo === 'ENSAIO' && e === 'COMPLETED' && achou);
  }

  function startPolling(id) {
    if (pollTimer) return;
    pollTimer = setInterval(async () => {
      try {
        const d = await api.post(endpoint, { action: 'status', id });
        if (d.success) renderJob(d.job, d.alertas);
      } catch (e) { /* mantém o polling */ }
    }, 5000);
  }
  function stopPolling() { if (pollTimer) { clearInterval(pollTimer); pollTimer = null; } }

  async function action(name, payload, button, busy) {
    const original = button.textContent;
    button.disabled = true;
    button.textContent = busy;
    try {
      const d = await api.post(endpoint, { action: name, ...payload });
      if (!d.success) throw new Error(d.message || 'Não foi possível concluir.');
      $('#result').hidden = true;
      renderJob(d.job, d.alertas);
    } catch (error) {
      showResult(error.message, 'error');
    } finally {
      button.textContent = original;
      updateButtons();
    }
  }

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (window.DateField.invalid(initial) || window.DateField.invalid(final)) { showResult('Data inválida: use dia/mês/ano com 4 dígitos no ano (ex.: 29/03/2026).', 'error'); return; }
    const de = window.DateField.iso(initial);
    const ate = window.DateField.iso(final);
    const tables = [...document.querySelectorAll('input[name="tables"]:checked')].map((c) => c.value);
    if (!de || !ate) { showResult('Informe as datas inicial e final.', 'error'); return; }
    if (de > ate) { showResult('A data inicial não pode ser posterior à data final.', 'error'); return; }
    if (tables.length === 0) { showResult('Escolha ao menos uma tabela.', 'error'); return; }
    await action('start', { initialDate: de, finalDate: ate, mode: $('#mode').value, tables }, runButton, 'Iniciando…');
    if (currentJob && currentJob.id) showResult('Agendada. O servidor processa em segundo plano; você pode fechar esta tela.', 'success');
  });

  applyButton.addEventListener('click', () => action('applyFound', { ensaioId: currentJob ? currentJob.id : 0 }, applyButton, 'Agendando…'));
  stopButton.addEventListener('click', () => action('stop', {}, stopButton, 'Interrompendo…'));
  resumeButton.addEventListener('click', () => action('resume', {}, resumeButton, 'Retomando…'));
  retryButton.addEventListener('click', () => action('retryFailed', {}, retryButton, 'Agendando…'));

  (async () => {
    try {
      const d = await api.post(endpoint, { action: 'status' });
      if (d.success) renderJob(d.job, d.alertas);
    } catch (e) { /* sem job ainda */ }
  })();
})();
