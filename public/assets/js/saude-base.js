(() => {
  const endpoint = '/api/cycle/saude/base.php';
  const TABELAS_FURK = ['sales', 'dynamicstatus', 'credit', 'refund'];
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

  // Quadro destacado: de que data a que data reler, em qual tela/script. Só texto vindo do servidor, sempre escapado.
  function periodoTexto(r) {
    if (!r.inicio) return 'Período: a definir (informe a data da última carga confiável)';
    if (Array.isArray(r.dias) && r.dias.length > 0 && r.dias.length <= 5) {
      return `Dia(s) a ler: ${r.dias.map(dataBr).join(', ')}`;
    }
    return r.inicio === r.fim ? `Período a ler: ${dataBr(r.inicio)}` : `Período a ler: ${dataBr(r.inicio)} a ${dataBr(r.fim)}`;
  }

  // Botão (ADMIN/SUPERVISOR), atalho para outra tela e texto pronto para a equipe do servidor.
  function acoesHtml(r, podeAgir) {
    const partes = [];
    if (r.texto_equipe) partes.push(`<code>${esc(r.texto_equipe)}</code>`);
    if (r.acao && podeAgir) {
      partes.push(`<p><button class="btn btn-primary btn-small" type="button" data-rec-acao="${esc(r.acao.tipo)}" data-inicio="${esc(r.acao.inicio)}" data-fim="${esc(r.acao.fim)}">${esc(r.acao.rotulo)}</button></p>`);
    } else if (r.acao) {
      partes.push('<p class="rec-como">Seu perfil não pode usar este botão: peça a um administrador ou supervisor.</p>');
    }
    if (r.link) partes.push(`<p><a class="btn btn-primary btn-small" href="${esc(r.link.href)}">${esc(r.link.rotulo)}</a></p>`);
    return partes.join('');
  }

  function mostrarResultado(texto, erro) {
    const box = $('#result');
    box.hidden = false;
    box.className = `panel ${erro ? 'error' : 'success'}`;
    box.textContent = texto;
  }

  async function executarAcao(botao) {
    const { recAcao, inicio, fim } = botao.dataset;
    const recuperar = recAcao === 'recuperar_periodo';
    const pergunta = recuperar
      ? `Buscar na Furk o que mudou de ${dataBr(inicio)} a ${dataBr(fim)} e atualizar a base?`
      : 'Corrigir agora as linhas diferentes da bi_insight?';
    if (!window.confirm(pergunta)) return;
    botao.disabled = true;
    try {
      if (recuperar) {
        await api.post('/api/cycle/atualiza/alteracoes.php', { action: 'start', initialDate: inicio, finalDate: fim, mode: 'GRAVAR', tables: TABELAS_FURK });
      } else {
        await api.post('/api/cycle/saude/reparo.php');
      }
      await load();
      mostrarResultado('Pedido registrado. O sistema executa em segundo plano; você pode fechar esta tela.', false);
    } catch (e) {
      botao.disabled = false;
      mostrarResultado(e.message || 'Não foi possível registrar o pedido.', true);
    }
  }

  function renderRecuperacao(itens, podeAgir) {
    const box = $('#recuperacaoBox');
    box.hidden = itens.length === 0;
    if (itens.length === 0) { box.innerHTML = ''; return; }
    // Roteiro: o que está errado, o período (se houver) e os passos numerados, na ordem em que devem ser feitos.
    box.innerHTML = '<h4>O que fazer agora (roteiro)</h4>' + itens.map((r, i) => {
      const passos = Array.isArray(r.passos) && r.passos.length
        ? `<ol class="rec-passos">${r.passos.map((p) => `<li>${esc(p)}</li>`).join('')}</ol>`
        : `<p class="rec-como">${esc(r.como)}</p>`;
      const periodo = r.inicio ? `<p class="rec-periodo">${esc(periodoTexto(r))}</p>` : '';
      return `<div class="rec-item"><p class="rec-titulo">${itens.length > 1 ? `Problema ${i + 1}: ` : ''}${esc(r.titulo)}</p>${periodo}${passos}${acoesHtml(r, podeAgir)}</div>`;
    }).join('');
  }

  function render(d) {
    const ok = d.status === 'OK';
    $('#cardStatus').innerHTML = badge(ok, 'Saudável', 'Atenção');
    $('#cardCompleta').textContent = d.rotina_em_andamento ? 'EM ANDAMENTO agora (as telas de carga ficam bloqueadas até terminar)' : cardRotina(d.rotinas.completa);
    $('#cardHoraria').textContent = cardRotina(d.rotinas.bi);

    const cb = d.checkbase;
    $('#cardGerado').textContent = cb ? `${dataBr(cb.gerado_em)} ${String(cb.gerado_em).slice(11, 16)}` : '-';

    const alertas = d.alertas || [];
    $('#alertasPanel').hidden = alertas.length === 0;
    $('#alertasLista').innerHTML = alertas.map((a) => `<li>${esc(a)}</li>`).join('');

    renderRecuperacao(d.recuperacao || [], d.pode_agir === true);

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
      $('#biNota').textContent = `Últimos ${cb.dias_bi} dias da bi_insight (${Number(cb.bi.linhas).toLocaleString('pt-BR')} linhas).`
        + (d.bi_corrigida_em ? ` As diferenças abaixo já foram corrigidas em ${dataBr(d.bi_corrigida_em)} às ${String(d.bi_corrigida_em).slice(11, 16)}; a tabela se atualiza na próxima conferência.` : '');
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
      $('#result').className = 'panel';
    } catch (e) {
      const box = $('#result');
      box.hidden = false;
      box.textContent = e.message || 'Não foi possível carregar a saúde da base.';
    }
  }

  $('#recuperacaoBox').addEventListener('click', (evento) => {
    const botao = evento.target.closest('[data-rec-acao]');
    if (botao) executarAcao(botao);
  });

  load();
  setInterval(load, 60000);   // atualiza sozinha a cada minuto
})();
