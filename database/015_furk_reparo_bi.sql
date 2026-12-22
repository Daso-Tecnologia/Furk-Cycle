-- Pedidos de correção da bi_insight (tela Saúde da base) e sinal de vida do agendador do projeto.
-- Criadas automaticamente por src/Sync/ReparoBiRepository.php; este arquivo documenta o esquema.
-- Só contagens/datas: sem número de bilhete nem dado pessoal.
CREATE TABLE IF NOT EXISTS furk_reparo_bi (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    origem ENUM('AUTO','MANUAL') NOT NULL,
    usuario_id BIGINT UNSIGNED NULL,                   -- quem pediu (MANUAL)
    conferencia_id BIGINT UNSIGNED NOT NULL DEFAULT 0, -- furk_rotina_execucao.id já tratado por este pedido
    estado ENUM('QUEUED','RUNNING','CONFIRMAR','COMPLETED','ERROR') NOT NULL DEFAULT 'QUEUED',
    tentativas INT UNSIGNED NOT NULL DEFAULT 0,
    encontradas INT UNSIGNED NULL,
    restantes INT UNSIGNED NULL,
    progresso VARCHAR(255) NULL,
    erro VARCHAR(300) NULL,
    heartbeat DATETIME NULL,
    criado_em DATETIME NOT NULL,
    finalizado_em DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_reparo_bi_estado (estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS furk_agendador_sinal (
    nome VARCHAR(40) NOT NULL,
    visto_em DATETIME NOT NULL,
    PRIMARY KEY (nome)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
