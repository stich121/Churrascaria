-- Schema da Área do Funcionário - Churrascaria Pampulha
-- Importe este arquivo na aba "SQL" (ou "Importar") do phpMyAdmin, dentro do banco u654041352_Reserva.

CREATE TABLE IF NOT EXISTS funcionarios (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(100) NOT NULL,
    usuario VARCHAR(50) NOT NULL UNIQUE,
    senha_hash VARCHAR(255) NOT NULL,
    nivel TINYINT UNSIGNED NOT NULL,
    ativo TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_funcionarios_nivel CHECK (nivel IN (1, 2, 3, 4))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tipos_reserva (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(60) NOT NULL,
    criado_por INT UNSIGNED NULL,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_tipos_reserva_nome (nome),
    CONSTRAINT fk_tipos_reserva_funcionario FOREIGN KEY (criado_por) REFERENCES funcionarios(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS reservas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nome_cliente VARCHAR(100) NOT NULL,
    telefone VARCHAR(20) NOT NULL,
    churrascaria VARCHAR(60) NOT NULL DEFAULT 'Churrascaria Pampulha',
    tipo_reserva VARCHAR(60) NULL,
    data_pedido DATE NULL,
    data_reserva DATE NOT NULL,
    hora_reserva TIME NOT NULL,
    pessoas SMALLINT UNSIGNED NOT NULL,
    mesas_alocadas VARCHAR(120) NULL,
    pessoas_compareceram SMALLINT UNSIGNED NULL,
    valor DECIMAL(10,2) NOT NULL DEFAULT 0,
    status_reserva VARCHAR(20) NOT NULL DEFAULT 'Reservado',
    confirmacao VARCHAR(20) NOT NULL DEFAULT 'Pendente',
    observacao VARCHAR(255) NULL,
    funcionario_id INT UNSIGNED NOT NULL,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_reservas_funcionario FOREIGN KEY (funcionario_id) REFERENCES funcionarios(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_reservas_data ON reservas (data_reserva, hora_reserva);

-- Controle de força bruta no login: registra tentativas falhas por IP e bloqueia
-- temporariamente após exceder o limite (ver constantes LOGIN_* em auth.php).
CREATE TABLE IF NOT EXISTS login_attempts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip VARCHAR(45) NOT NULL,
    tentativas INT UNSIGNED NOT NULL DEFAULT 1,
    primeira_tentativa TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ultima_tentativa TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    bloqueado_until TIMESTAMP NULL,
    UNIQUE KEY uq_login_attempts_ip (ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mesas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    capacidade TINYINT UNSIGNED NOT NULL,
    churrascaria VARCHAR(60) NOT NULL DEFAULT 'Churrascaria Pampulha',
    quantidade SMALLINT UNSIGNED NOT NULL,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_mesas_capacidade CHECK (capacidade IN (2, 4, 6))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS clientes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(100) NOT NULL,
    telefone VARCHAR(20) NOT NULL,
    churrascaria VARCHAR(60) NOT NULL DEFAULT 'Churrascaria Pampulha',
    data_nascimento DATE NULL,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_clientes_telefone (telefone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Histórico de alterações (historico.php): quem mudou o quê, quando, com antes/depois
-- de cada campo em JSON. O sistema também cria esta tabela sozinho na primeira gravação.
CREATE TABLE IF NOT EXISTS historico_alteracoes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    criado_em DATETIME NOT NULL,
    funcionario_id INT UNSIGNED NULL,
    funcionario_nome VARCHAR(100) NOT NULL DEFAULT '',
    entidade VARCHAR(30) NOT NULL,
    entidade_id INT UNSIGNED NULL,
    acao VARCHAR(20) NOT NULL,
    descricao VARCHAR(255) NOT NULL DEFAULT '',
    churrascaria VARCHAR(60) NULL,
    alteracoes TEXT NULL,
    ip VARCHAR(45) NULL,
    KEY idx_historico_data (criado_em),
    KEY idx_historico_entidade (entidade, entidade_id),
    KEY idx_historico_funcionario (funcionario_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- CRM (crm.php, só o desenvolvedor nesta fase): conversas de WhatsApp, Messenger e Instagram.
-- O sistema também cria e atualiza estas tabelas sozinho (crmGarantirTabelas em lib/Crm.php, com a
-- versão do banco guardada em crm_ajustes): não precisa rodar este trecho no phpMyAdmin.
CREATE TABLE IF NOT EXISTS crm_ajustes (
    chave VARCHAR(60) NOT NULL PRIMARY KEY,
    valor TEXT NULL,
    atualizado_em DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_conversas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    canal VARCHAR(20) NOT NULL,
    contato_externo VARCHAR(64) NOT NULL,
    conta VARCHAR(64) NOT NULL DEFAULT '',
    nome_contato VARCHAR(200) NOT NULL DEFAULT '',
    usuario_social VARCHAR(100) NULL,
    telefone VARCHAR(20) NULL,
    cliente_id INT UNSIGNED NULL,
    estado VARCHAR(20) NOT NULL DEFAULT 'aberta',
    responsavel_id INT UNSIGNED NULL,
    responsavel_nome VARCHAR(100) NULL,
    descadastrado TINYINT(1) NOT NULL DEFAULT 0,
    descadastrado_em DATETIME NULL,
    nao_lidas INT UNSIGNED NOT NULL DEFAULT 0,
    ultima_msg_cliente_em DATETIME NULL,
    ultima_msg_equipe_em DATETIME NULL,
    ultima_msg_em DATETIME NULL,
    ultima_msg_previa VARCHAR(200) NOT NULL DEFAULT '',
    aviso_ausencia_em DATETIME NULL,
    menu_em DATETIME NULL,
    criado_em DATETIME NOT NULL,
    UNIQUE KEY uq_crm_conversa_conta (canal, conta, contato_externo),
    KEY idx_crm_conversa_ultima (ultima_msg_em),
    KEY idx_crm_conversa_cliente (cliente_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_mensagens (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    conversa_id INT UNSIGNED NOT NULL,
    direcao VARCHAR(10) NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    corpo TEXT NULL,
    meta_id VARCHAR(500) NULL,
    meta_id_hash CHAR(64) NULL,
    status VARCHAR(20) NOT NULL DEFAULT '',
    erro VARCHAR(255) NULL,
    midia_tipo VARCHAR(20) NULL,
    midia_id VARCHAR(200) NULL,
    midia_url TEXT NULL,
    midia_mime VARCHAR(120) NULL,
    midia_nome VARCHAR(200) NULL,
    template_nome VARCHAR(120) NULL,
    template_categoria VARCHAR(30) NULL,
    botoes TEXT NULL,
    cobravel TINYINT(1) NOT NULL DEFAULT 0,
    human_agent TINYINT(1) NOT NULL DEFAULT 0,
    fora_do_sistema TINYINT(1) NOT NULL DEFAULT 0,
    automatica TINYINT(1) NOT NULL DEFAULT 0,
    reserva_id INT UNSIGNED NULL,
    autor_id INT UNSIGNED NULL,
    autor_nome VARCHAR(100) NULL,
    criado_em DATETIME NOT NULL,
    atualizado_em DATETIME NULL,
    UNIQUE KEY uq_crm_mensagem_meta (meta_id_hash),
    KEY idx_crm_mensagem_conversa (conversa_id, id),
    KEY idx_crm_mensagem_criado (criado_em),
    KEY idx_crm_mensagem_reserva (reserva_id),
    CONSTRAINT fk_crm_mensagem_conversa FOREIGN KEY (conversa_id) REFERENCES crm_conversas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_eventos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    recebido_em DATETIME NOT NULL,
    corpo_hash CHAR(64) NOT NULL,
    objeto VARCHAR(40) NOT NULL DEFAULT '',
    corpo MEDIUMTEXT NOT NULL,
    processado_em DATETIME NULL,
    erro VARCHAR(255) NULL,
    tentativas TINYINT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uq_crm_evento_hash (corpo_hash),
    KEY idx_crm_evento_recebido (recebido_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_templates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(120) NOT NULL,
    idioma VARCHAR(15) NOT NULL,
    categoria VARCHAR(30) NOT NULL DEFAULT '',
    status VARCHAR(30) NOT NULL DEFAULT '',
    corpo TEXT NULL,
    variaveis TINYINT UNSIGNED NOT NULL DEFAULT 0,
    botoes TEXT NULL,
    mapa_variaveis TEXT NULL,
    suportado TINYINT(1) NOT NULL DEFAULT 0,
    motivo VARCHAR(120) NULL,
    exemplo TINYINT(1) NOT NULL DEFAULT 0,
    sincronizado_em DATETIME NOT NULL,
    UNIQUE KEY uq_crm_template (nome, idioma)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_etiquetas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(40) NOT NULL,
    cor VARCHAR(7) NOT NULL DEFAULT '#8b2e2e',
    UNIQUE KEY uq_crm_etiqueta_nome (nome)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_conversa_etiquetas (
    conversa_id INT UNSIGNED NOT NULL,
    etiqueta_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (conversa_id, etiqueta_id),
    CONSTRAINT fk_crm_ce_conversa FOREIGN KEY (conversa_id) REFERENCES crm_conversas(id) ON DELETE CASCADE,
    CONSTRAINT fk_crm_ce_etiqueta FOREIGN KEY (etiqueta_id) REFERENCES crm_etiquetas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS crm_respostas_rapidas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    atalho VARCHAR(30) NOT NULL,
    texto TEXT NOT NULL,
    criado_em DATETIME NOT NULL,
    UNIQUE KEY uq_crm_resposta_atalho (atalho)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Envios em lote (crm-envios.php e crm-cron.php): lembretes, parabéns e campanhas.
CREATE TABLE IF NOT EXISTS crm_lotes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tipo VARCHAR(20) NOT NULL,
    descricao VARCHAR(200) NOT NULL DEFAULT '',
    template_id INT UNSIGNED NULL,
    template_nome VARCHAR(120) NULL,
    template_categoria VARCHAR(30) NULL,
    total INT UNSIGNED NOT NULL DEFAULT 0,
    automatico TINYINT(1) NOT NULL DEFAULT 0,
    criado_por_id INT UNSIGNED NULL,
    criado_por_nome VARCHAR(100) NULL,
    criado_em DATETIME NOT NULL,
    KEY idx_crm_lote_criado (criado_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- "chave" única impede mandar duas vezes o mesmo lembrete/parabéns (campanha fica sem chave).
CREATE TABLE IF NOT EXISTS crm_envios (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    lote_id INT UNSIGNED NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    chave VARCHAR(120) NULL,
    cliente_id INT UNSIGNED NULL,
    reserva_id INT UNSIGNED NULL,
    nome VARCHAR(100) NOT NULL DEFAULT '',
    telefone VARCHAR(20) NOT NULL,
    variaveis TEXT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pendente',
    erro VARCHAR(255) NULL,
    conversa_id INT UNSIGNED NULL,
    mensagem_id INT UNSIGNED NULL,
    criado_em DATETIME NOT NULL,
    tentado_em DATETIME NULL,
    enviado_em DATETIME NULL,
    UNIQUE KEY uq_crm_envio_chave (chave),
    KEY idx_crm_envio_lote (lote_id, status),
    KEY idx_crm_envio_status (status),
    KEY idx_crm_envio_reserva (reserva_id),
    KEY idx_crm_envio_cliente (cliente_id),
    CONSTRAINT fk_crm_envio_lote FOREIGN KEY (lote_id) REFERENCES crm_lotes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Relatórios do CRM: resultado das conversas (venda/perda; a reserva criada pelo CRM vira venda sozinha)
CREATE TABLE IF NOT EXISTS crm_vendas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    conversa_id INT UNSIGNED NULL,
    resultado VARCHAR(10) NOT NULL DEFAULT 'ganha',
    tipo VARCHAR(20) NULL,
    descricao VARCHAR(200) NULL,
    valor DECIMAL(10,2) NOT NULL DEFAULT 0,
    pessoas SMALLINT UNSIGNED NULL,
    motivo VARCHAR(20) NULL,
    churrascaria VARCHAR(60) NULL,
    reserva_id INT UNSIGNED NULL,
    automatica TINYINT(1) NOT NULL DEFAULT 0,
    funcionario_id INT UNSIGNED NULL,
    funcionario_nome VARCHAR(100) NULL,
    criado_em DATETIME NOT NULL,
    UNIQUE KEY uq_crm_venda_reserva (reserva_id),
    KEY idx_crm_venda_criado (criado_em),
    KEY idx_crm_venda_conversa (conversa_id),
    CONSTRAINT fk_crm_venda_conversa FOREIGN KEY (conversa_id) REFERENCES crm_conversas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Quem assumiu, encerrou ou reabriu cada conversa (relatório por pessoa)
CREATE TABLE IF NOT EXISTS crm_atividades (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    conversa_id INT UNSIGNED NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    funcionario_id INT UNSIGNED NULL,
    funcionario_nome VARCHAR(100) NULL,
    criado_em DATETIME NOT NULL,
    KEY idx_crm_atividade_criado (criado_em),
    KEY idx_crm_atividade_conversa (conversa_id),
    CONSTRAINT fk_crm_atividade_conversa FOREIGN KEY (conversa_id) REFERENCES crm_conversas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Funil de eventos e orçamentos (aniversários, confraternizações, casamentos)
CREATE TABLE IF NOT EXISTS crm_oportunidades (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    conversa_id INT UNSIGNED NULL,
    cliente_id INT UNSIGNED NULL,
    nome VARCHAR(100) NOT NULL,
    telefone VARCHAR(20) NULL,
    churrascaria VARCHAR(60) NULL,
    tipo VARCHAR(20) NOT NULL DEFAULT 'outro',
    etapa VARCHAR(15) NOT NULL DEFAULT 'novo',
    valor DECIMAL(10,2) NOT NULL DEFAULT 0,
    data_evento DATE NULL,
    pessoas SMALLINT UNSIGNED NULL,
    retorno_em DATE NULL,
    retorno_nota VARCHAR(200) NULL,
    retorno_avisado_em DATE NULL,
    observacao TEXT NULL,
    motivo_perda VARCHAR(20) NULL,
    venda_id INT UNSIGNED NULL,
    responsavel_id INT UNSIGNED NULL,
    responsavel_nome VARCHAR(100) NULL,
    criado_por_nome VARCHAR(100) NULL,
    criado_em DATETIME NOT NULL,
    atualizado_em DATETIME NOT NULL,
    etapa_em DATETIME NOT NULL,
    KEY idx_crm_oportunidade_etapa (etapa, etapa_em),
    KEY idx_crm_oportunidade_retorno (retorno_em),
    KEY idx_crm_oportunidade_conversa (conversa_id),
    CONSTRAINT fk_crm_oportunidade_conversa FOREIGN KEY (conversa_id) REFERENCES crm_conversas(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Pesquisa de satisfação depois da visita
CREATE TABLE IF NOT EXISTS crm_pesquisas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reserva_id INT UNSIGNED NOT NULL,
    conversa_id INT UNSIGNED NULL,
    nome VARCHAR(100) NOT NULL DEFAULT '',
    telefone VARCHAR(20) NOT NULL DEFAULT '',
    churrascaria VARCHAR(60) NULL,
    data_visita DATE NULL,
    nota TINYINT UNSIGNED NULL,
    resposta VARCHAR(60) NULL,
    comentario TEXT NULL,
    alerta TINYINT(1) NOT NULL DEFAULT 0,
    tratada_em DATETIME NULL,
    tratada_por VARCHAR(100) NULL,
    tratamento VARCHAR(500) NULL,
    enviada_em DATETIME NOT NULL,
    respondida_em DATETIME NULL,
    UNIQUE KEY uq_crm_pesquisa_reserva (reserva_id),
    KEY idx_crm_pesquisa_enviada (enviada_em),
    KEY idx_crm_pesquisa_alerta (alerta, tratada_em),
    KEY idx_crm_pesquisa_conversa (conversa_id),
    CONSTRAINT fk_crm_pesquisa_conversa FOREIGN KEY (conversa_id) REFERENCES crm_conversas(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Mensagens agendadas para uma conversa específica
CREATE TABLE IF NOT EXISTS crm_agendadas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    conversa_id INT UNSIGNED NOT NULL,
    texto TEXT NOT NULL,
    template_id INT UNSIGNED NULL,
    variaveis TEXT NULL,
    enviar_em DATETIME NOT NULL,
    cancelar_se_responder TINYINT(1) NOT NULL DEFAULT 0,
    status VARCHAR(15) NOT NULL DEFAULT 'pendente',
    erro VARCHAR(255) NULL,
    mensagem_id INT UNSIGNED NULL,
    criado_por_id INT UNSIGNED NULL,
    criado_por_nome VARCHAR(100) NULL,
    criado_em DATETIME NOT NULL,
    tentado_em DATETIME NULL,
    enviado_em DATETIME NULL,
    KEY idx_crm_agendada_fila (status, enviar_em),
    KEY idx_crm_agendada_conversa (conversa_id),
    CONSTRAINT fk_crm_agendada_conversa FOREIGN KEY (conversa_id) REFERENCES crm_conversas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Controle de uso (tokens) das respostas sugeridas por IA
CREATE TABLE IF NOT EXISTS crm_ia_usos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    conversa_id INT UNSIGNED NULL,
    funcionario_id INT UNSIGNED NULL,
    modelo VARCHAR(60) NOT NULL,
    tokens_entrada INT UNSIGNED NOT NULL DEFAULT 0,
    tokens_saida INT UNSIGNED NOT NULL DEFAULT 0,
    ok TINYINT(1) NOT NULL DEFAULT 0,
    criado_em DATETIME NOT NULL,
    KEY idx_crm_ia_criado (criado_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Primeiro administrador (nível 3). Gere o hash localmente com
-- `php -r "echo password_hash('SUA_SENHA', PASSWORD_DEFAULT);"` e cole no lugar de
-- COLE_O_HASH_AQUI antes de rodar este INSERT uma vez na aba SQL do phpMyAdmin.
INSERT INTO funcionarios (nome, usuario, senha_hash, nivel) VALUES
('Matheus Dias', 'Matheus.dias', 'COLE_O_HASH_AQUI', 3);
