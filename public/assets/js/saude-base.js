(() => {
  const endpoint = '/api/cycle/saude/base.php';
  const $ = (id) => document.querySelector(id);

  // Escapa texto antes de inserir no HTML (os dados vêm do servidor, mas nunca confiamos em HTML).
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  // So a data (DD/MM/AAAA): a Furk informa updatedAt sem hora e o banco guarda 00:00:00, que nao significa nada.
  const dataBr = (s) => (s ? String(s).slice(0, 10).replace(/^(\d{4})-(\d{2})-(\d{2})$/, '$3/$2/$1') : '-');
  const idade = (min) => {
    if (min == null) return '';
    if (min < 90) return `há ${min} min`;
    if (min < 48 * 60) return `há ${Math.round(min / 60)} h`;
    return `há ${Math.round(min / 1440)} dias`;
  };
  const badge = (ok, textoOk, textoErro) => `<span class="badge ${ok ? 'badge-success' : 'badge-error'}">${esc(ok ? textoOk : textoErro)}</span>`;

  function cardRotina(r) {
    if (!r) return 'nunca executou';
    return `${r.status === 'OK' ? 'OK' : 'ERRO'} · ${idade(r.idade_min)}`;
  }

  function render(d) {
    const ok = d.status === 'OK';
    $('#cardStatus').innerHTML = badge(ok, 'Saudável', 'Atenção');
    $('#cardCompleta').textContent = cardRotina(d.rotinas.completa);
    $('#cardHoraria').textContent = cardRotina(d.rotinas.bi);

    const cb = d.checkbase;
    $('#cardGerado').textContent = cb ? `${dataBr(cb.gerado_em)} ${String(cb.gerado_em).slice(11, 16)}` : '-';

    const alertas = d.alertas || [];
    $('#alertasPanel').hidden = alertas.length === 0;
    $('#alertasLista').innerHTML = alertas.map((a) => `<li>${esc(a)}</li>`).join('');

    if (!cb) {
      ['#coberturaBody', '#biBody', '#historicoBody'].forEach((s) => { $(s).innerHTML = ''; });
      $('#jobsTexto').textContent = 'Sem conferência registrada ainda.';
      return;
    }

    const n0 = (v) => (v == null ? '-' : Number(v).toLocaleString('pt-BR'));
    const n1 = (v) => (v == null ? '-' : Number(v).toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 }));
    $('#thTotal').textContent = `Total nos últimos ${cb.dias} dias`;
    $('#coberturaNota').textContent = 'Registros por data de emissão. Créditos e reembolsos só existem depois de um evento posterior à emissão (cancelamento, devolução), por isso os dias mais recentes aparecem menores e crescem nos dias seguintes.';
    $('#coberturaBody').innerHTML = Object.keys(cb.defasagem || cb.cobertura || {}).map((nome) => {
      const v = (cb.volume || {})[nome] || {};
      const def = (cb.defasagem || {})[nome] || {};
      return `<tr><td>${esc(nome)}</td><td>${n0(v.ontem)}</td><td>${n1(v.media_7d)}</td><td>${n0(v.total)}</td><td>${esc(dataBr(def.ultima))}</td></tr>`;
    }).join('');

    if (cb.bi && cb.bi.colunas) {
      $('#biNota').textContent = `Últimos ${cb.dias_bi} dias da bi_insight (${Number(cb.bi.linhas).toLocaleString('pt-BR')} linhas).`;
      $('#biBody').innerHTML = Object.entries(cb.bi.colunas).map(([col, c]) =>
        `<tr><td>${esc(col)}</td><td>${Number(c.cobertas).toLocaleString('pt-BR')}</td><td>${c.divergentes === 0 ? '<span class="badge badge-success">0</span>' : `<span class="badge badge-warning">${esc(c.divergentes)}</span>`}</td></tr>`).join('');
    } else {
      $('#biNota').textContent = 'Não foi possível conferir a bi_insight nesta execução.';
      $('#biBody').innerHTML = '';
    }

    const j = cb.jobs || {};
    $('#jobsTexto').textContent = `Recursiva: ${j.recursiva_ativa ? 'ATIVA' : 'parada'} · Consolidada: ${j.consolidada_ativa ? 'ATIVA' : 'parada'} · jobs presos: ${j.presos ?? 0} · jobs em erro: ${j.em_erro ?? 0}`;

    $('#historicoBody').innerHTML = (d.historico || []).map((h) =>
      `<tr><td>${h.tipo === 'completa' ? 'Diária completa' : 'Horária bi_insight'}</td><td>${esc(dataBr(h.finalizado_em))} ${esc(String(h.finalizado_em).slice(11, 16))}</td><td>${badge(h.status === 'OK', 'OK', 'ERRO')}</td><td>${esc(h.erros)}</td><td>${esc(h.segundos)} s</td></tr>`).join('');
  }

  async function load() {
    try {
      render(await api.get(endpoint));
      $('#result').hidden = true;
    } catch (e) {
      const box = $('#result');
      box.hidden = false;
      box.textContent = e.message || 'Não foi possível carregar a saúde da base.';
    }
  }

  load();
  setInterval(load, 60000);   // a tela só consulta: atualiza sozinha a cada minuto
})();
