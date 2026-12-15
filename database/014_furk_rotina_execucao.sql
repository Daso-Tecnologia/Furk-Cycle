-- Histórico das execuções das rotinas agendadas (rotina diária completa e correção horária da bi_insight)
-- e o resultado do CheckBase (saúde da base) de cada execução. Só contagens/datas: sem número de bilhete nem dado pessoal.
-- É criada automaticamente pelo script rotina_diaria.php (CREATE TABLE IF NOT EXISTS); este arquivo documenta o esquema.
CREATE TABLE IF NOT EXISTS furk_rotina_execucao (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tipo VARCHAR(10) NOT NULL,                  -- 'completa' (06:00) ou 'bi' (horária)
    iniciado_em DATETIME NOT NULL,
    finalizado_em DATETIME NOT NULL,
    status VARCHAR(10) NOT NULL,                -- 'OK' ou 'ERRO'
    erros INT UNSIGNED NOT NULL DEFAULT 0,
    segundos INT UNSIGNED NOT NULL DEFAULT 0,
    resumo TEXT NULL,                           -- JSON: totais por etapa
    checkbase MEDIUMTEXT NULL,                  -- JSON: resultado do CheckBase
    PRIMARY KEY (id),
    KEY idx_rotina_execucao_tipo (tipo, finalizado_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
