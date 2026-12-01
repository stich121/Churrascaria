<?php
// CRM: ajustes, horário de atendimento e automações.
// - Ajustes ficam na tabela crm_ajustes (chave/valor), editados em Ajustes do CRM > Automações.
//   Credenciais da Meta NÃO ficam aqui: continuam só no config.php, fora da public_html.
// - O que acontece depois de cada mensagem recebida (crmPosEntrada): descadastro ("SAIR"), clique no
//   botão do lembrete ("Confirmar"/"Cancelar") e a mensagem de fora do horário (uma vez por período
//   fechado, como no Projeto-X: conversations/inbound/away.ts).
// - crmRodarAutomacoes(): lembrete na véspera, parabéns no dia e a fila de envios. Roda pelo cron
//   (crm-cron.php) ou pelo botão "Rodar agora" das configurações. Tudo começa DESLIGADO.

const CRM_AJUSTES_PADRAO = [
    // Modelos por finalidade (id em crm_templates; vazio = não configurado)
    'modelo_lembrete' => '',
    'modelo_aniversario' => '',
    'modelo_confirmacao' => '',
    'modelo_retomar' => '',
    'modelo_pesquisa' => '',
    'modelo_retorno' => '',
    // Funil de eventos: aviso no celular/computador no dia de retornar
    'funil_aviso' => '1',
    'funil_aviso_hora' => '09:00',
    // Pesquisa de satisfação (no dia seguinte à reserva)
    'auto_pesquisa' => '0',
    'auto_pesquisa_hora' => '11:00',
    'auto_pesquisa_ultimo_dia' => '',
    'pesquisa_link_pampulha' => '',
    'pesquisa_link_casarao' => '',
    'pesquisa_alerta_funcionario' => '',
    'pesquisa_texto_alta' => 'Que bom, {nome}! Ficamos muito felizes. Se puder, deixe sua avaliação no Google, ajuda muito: {link}',
    'pesquisa_texto_sem_link' => 'Que bom, {nome}! Ficamos muito felizes e esperamos você de novo.',
    'pesquisa_texto_baixa' => 'Sentimos muito, {nome}. Conte para a gente o que aconteceu? Um responsável vai ler a sua mensagem.',
    // Clientes que sumiram
    'retorno_dias' => '90',
    // Menu com botões (WhatsApp, Messenger e Instagram)
    'menu_auto' => '0',
    'menu_texto' => '{saudacao}, {nome}! Aqui é da {churrascaria}. Como podemos ajudar?',
    'menu_opcoes' => '',
    // Respostas sugeridas por IA (opcional, paga por uso)
    'ia_ativa' => '0',
    'ia_informacoes' => '',
    'ia_limite_dia' => '100',
    // Limpeza de clientes: grupos marcados como "não são a mesma pessoa"
    'duplicados_ignorados' => '',
    // Lembrete automático das reservas
    'auto_lembrete' => '0',
    'auto_lembrete_hora' => '10:00',
    'auto_lembrete_dias' => '1',
    'auto_lembrete_ultimo_dia' => '',
    // Parabéns automático
    'auto_aniversario' => '0',
    'auto_aniversario_hora' => '09:00',
    'auto_aniversario_ultimo_dia' => '',
    // Botões do lembrete
    'auto_confirmar_botao' => '1',
    'auto_cancelar_botao' => '0',
    'texto_confirmado' => 'Obrigado, {nome}! Sua reserva está confirmada: {proxima_reserva}. Até lá!',
    'texto_cancelamento' => 'Recebemos seu pedido, {nome}. Nossa equipe já vai cuidar disso e responde por aqui.',
    // Reserva criada pelo CRM
    'texto_reserva_criada' => 'Prontinho, {nome}! Sua reserva está feita: {proxima_reserva}. Qualquer mudança, é só avisar por aqui.',
    // Fora do horário
    'ausencia_ativa' => '0',
    'ausencia_texto' => '{saudacao}, {nome}! Estamos fora do horário de atendimento agora. Assim que abrirmos, respondemos por aqui. Se for reserva, já pode mandar o dia, o horário e o número de pessoas.',
    'horarios' => '',
    // Controle
    'cron_ultima_execucao' => '',
    'cron_ultimo_resumo' => '',
];

const CRM_DIAS_SEMANA_CURTOS = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

/** Todos os ajustes (padrão + o que foi salvo). Lidos uma vez por requisição. */
function crmAjustes(PDO $pdo, bool $recarregar = false): array
{
    static $cache = null;
    if ($cache !== null && !$recarregar) {
        return $cache;
    }

    $cache = CRM_AJUSTES_PADRAO;
    try {
        foreach ($pdo->query('SELECT chave, valor FROM crm_ajustes')->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            $cache[$linha['chave']] = (string) $linha['valor'];
        }
    } catch (PDOException $e) {
        // tabela ainda não existe: valem os padrões
    }

    return $cache;
}

function crmAjuste(PDO $pdo, string $chave): string
{
    return crmAjustes($pdo)[$chave] ?? '';
}

/** Grava ajustes (só chaves conhecidas) e recarrega o cache. */
function crmSalvarAjustes(PDO $pdo, array $valores): void
{
    $salvar = $pdo->prepare(
        'INSERT INTO crm_ajustes (chave, valor, atualizado_em) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE valor = VALUES(valor), atualizado_em = VALUES(atualizado_em)'
    );
    $agora = crmAgora();
    foreach ($valores as $chave => $valor) {
        if (array_key_exists($chave, CRM_AJUSTES_PADRAO)) {
            $salvar->execute([$chave, (string) $valor, $agora]);
        }
    }
    crmAjustes($pdo, true);
}

// ── Horário de atendimento ──────────────────────────────────────────────────────

/** Horário por dia da semana (0 = domingo): [['aberto' => bool, 'de' => 'HH:MM', 'ate' => 'HH:MM'], ...]. */
function crmHorarios(PDO $pdo): array
{
    $salvos = json_decode(crmAjuste($pdo, 'horarios'), true);
    $horarios = [];
    for ($dia = 0; $dia < 7; $dia++) {
        $item = is_array($salvos[$dia] ?? null) ? $salvos[$dia] : [];
        $horarios[$dia] = [
            'aberto' => array_key_exists('aberto', $item) ? (bool) $item['aberto'] : true,
            'de' => crmHoraValida((string) ($item['de'] ?? '')) ?? '11:00',
            'ate' => crmHoraValida((string) ($item['ate'] ?? '')) ?? '23:00',
        ];
    }

    return $horarios;
}

/** "9:5" não; "09:05" sim. Devolve a hora normalizada ou null. */
function crmHoraValida(string $hora): ?string
{
    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($hora), $m)) {
        return null;
    }

    return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
}

function crmMinutos(string $hora): int
{
    [$h, $m] = array_map('intval', explode(':', $hora));

    return $h * 60 + $m;
}

/** Aberto neste momento? Horário que passa da meia-noite (ex.: 18:00 às 01:00) vale. */
function crmAbertoEm(array $horarios, DateTime $quando): bool
{
    $minutos = (int) $quando->format('G') * 60 + (int) $quando->format('i');
    $dia = (int) $quando->format('w');

    $hoje = $horarios[$dia];
    if ($hoje['aberto']) {
        $de = crmMinutos($hoje['de']);
        $ate = crmMinutos($hoje['ate']);
        if ($ate > $de ? ($minutos >= $de && $minutos < $ate) : $minutos >= $de) {
            return true;
        }
    }

    $ontem = $horarios[($dia + 6) % 7];
    if ($ontem['aberto']) {
        $de = crmMinutos($ontem['de']);
        $ate = crmMinutos($ontem['ate']);
        if ($ate <= $de && $minutos < $ate) {
            return true; // resto do expediente de ontem, depois da meia-noite
        }
    }

    return false;
}

/** Houve uma abertura entre $de (exclusivo) e $ate (inclusivo)? */
function crmAbriuEntre(array $horarios, DateTime $de, DateTime $ate): bool
{
    $dia = (clone $de)->setTime(0, 0);
    $fim = (clone $ate)->setTime(0, 0);

    for ($i = 0; $dia <= $fim && $i < 400; $i++, $dia->modify('+1 day')) {
        $horario = $horarios[(int) $dia->format('w')];
        if (!$horario['aberto']) {
            continue;
        }
        $abertura = (clone $dia)->setTime(...array_map('intval', explode(':', $horario['de'])));
        if ($abertura > $de && $abertura <= $ate) {
            return true;
        }
    }

    return false;
}

// ── Textos com {variáveis} ──────────────────────────────────────────────────────

/**
 * Troca {nome}, {saudacao}, {proxima_reserva}... pelos valores do contexto (crmContexto). {nome} é o
 * primeiro nome (como nas respostas rápidas); {nome_completo} é o nome inteiro. Variável sem valor some,
 * e a pontuação em volta é arrumada ("Boa noite, !" vira "Boa noite!").
 */
function crmPreencherTexto(string $texto, array $contexto): string
{
    $preenchido = preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($contexto) {
        $chave = $m[1] === 'nome' ? 'primeiro_nome' : ($m[1] === 'nome_completo' ? 'nome' : $m[1]);

        return array_key_exists($chave, $contexto) ? (string) $contexto[$chave] : $m[0];
    }, $texto) ?? $texto;

    $preenchido = preg_replace('/,\s*([!?.,])/u', '$1', $preenchido) ?? $preenchido;
    $preenchido = preg_replace('/[ \t]{2,}/u', ' ', $preenchido) ?? $preenchido;

    return trim($preenchido);
}

// ── Depois de cada mensagem recebida ────────────────────────────────────────────

/**
 * Chamado pelo webhook depois de gravar a mensagem do contato. Nunca derruba o processamento do evento:
 * cada parte tem o próprio try/catch e vai para o log de erros se falhar.
 */
function crmPosEntrada(PDO $pdo, int $conversaId, array $dados, ?string $payload): void
{
    if (($dados['direcao'] ?? '') !== 'entrada') {
        return;
    }

    try {
        if ($dados['tipo'] === 'texto' && crmEhDescadastro((string) $dados['corpo'])) {
            crmDescadastrar($pdo, $conversaId);

            return;
        }

        $conversa = crmBuscarConversa($pdo, $conversaId);
        if ($conversa === null) {
            return;
        }

        // Toque num botão (lembrete, pesquisa ou menu): já tem resposta própria, sem fora do horário nem menu.
        if ($payload !== null && $payload !== '') {
            if ($conversa['canal'] === 'whatsapp'
                && (crmTratarBotaoReserva($pdo, $conversa, $payload, (string) $dados['corpo'])
                    || crmTratarBotaoPesquisa($pdo, $conversa, $payload, (string) $dados['corpo']))) {
                return;
            }
            if (crmTratarMenu($pdo, $conversa, $payload)) {
                return;
            }
        }

        // Texto depois de uma nota baixa é o comentário da pesquisa: fica guardado para o gerente.
        if ($dados['tipo'] === 'texto' && crmPesquisaComentario($pdo, $conversa, (string) $dados['corpo'])) {
            return;
        }

        crmAvisoAusencia($pdo, $conversa);
        crmMenuAutomatico($pdo, crmBuscarConversa($pdo, $conversaId) ?? $conversa, $dados);
    } catch (Throwable $e) {
        Logger::error('Falha nas automações depois da mensagem recebida', [
            'action' => 'crm_pos_entrada_falhou',
            'conversa_id' => $conversaId,
            'exception' => $e,
        ]);
    }
}

/**
 * Fora do horário: manda a mensagem de ausência uma vez por período fechado (de novo só se a casa
 * abriu depois do último aviso). Cliente descadastrado ou conversa encerrada pelo descadastro não recebe.
 */
function crmAvisoAusencia(PDO $pdo, array $conversa): bool
{
    if (crmAjuste($pdo, 'ausencia_ativa') !== '1' || !empty($conversa['descadastrado'])) {
        return false;
    }

    $fuso = new DateTimeZone(CRM_FUSO);
    $agora = new DateTime('now', $fuso);
    $horarios = crmHorarios($pdo);
    if (crmAbertoEm($horarios, $agora)) {
        return false;
    }

    $ultimo = $conversa['aviso_ausencia_em'] ?? null;
    if ($ultimo !== null && $ultimo !== '' && !crmAbriuEntre($horarios, new DateTime($ultimo, $fuso), $agora)) {
        return false; // já avisou neste mesmo período fechado
    }

    $texto = crmPreencherTexto(crmAjuste($pdo, 'ausencia_texto'), crmContexto($conversa, crmClienteDaConversa($pdo, $conversa), null));
    if ($texto === '') {
        return false;
    }

    // Marca antes de enviar: duas mensagens seguidas do cliente não geram dois avisos.
    $marcar = $pdo->prepare('UPDATE crm_conversas SET aviso_ausencia_em = ? WHERE id = ? AND (aviso_ausencia_em IS NULL OR aviso_ausencia_em = ?)');
    $marcar->execute([$agora->format('Y-m-d H:i:s'), $conversa['id'], $ultimo]);
    if ($marcar->rowCount() === 0) {
        return false;
    }

    $resultado = crmEnviarTexto($pdo, $conversa, $texto, ['id' => null, 'nome' => CRM_AUTOR_AUTOMATICO], ['automatica' => true]);

    return $resultado['ok'];
}

// ── Automações agendadas (cron) ─────────────────────────────────────────────────

/** O modelo escolhido para uma finalidade (lembrete, aniversario, confirmacao, retomar), se ainda pode ser usado. */
function crmTemplateFinalidade(PDO $pdo, string $finalidade): ?array
{
    $id = (int) crmAjuste($pdo, 'modelo_' . $finalidade);
    if ($id < 1) {
        return null;
    }

    $template = crmBuscarTemplate($pdo, $id);
    if ($template === null || $template['status'] !== 'APPROVED' || empty($template['suportado'])) {
        return null;
    }

    return $template;
}

/**
 * Roda as automações ligadas e a fila de envios. Devolve as linhas do resumo (para a tela e o cron).
 * Usa uma trava do MySQL: o cron e o botão "Rodar agora" nunca rodam ao mesmo tempo.
 */
function crmRodarAutomacoes(PDO $pdo, float $tempoMaximo = 45.0): array
{
    $linhas = [];
    if ((int) $pdo->query("SELECT GET_LOCK('crm_automacoes', 0)")->fetchColumn() !== 1) {
        return ['Outra execução das automações está em andamento. Tente de novo em instantes.'];
    }

    try {
        $agora = new DateTime('now', new DateTimeZone(CRM_FUSO));
        $hoje = $agora->format('Y-m-d');
        $horaAgora = $agora->format('H:i');
        $ajustes = crmAjustes($pdo, true);
        $autor = ['id' => null, 'nome' => CRM_AUTOR_AUTOMATICO];

        // Lembrete das reservas (padrão: as de amanhã, às 10:00).
        if ($ajustes['auto_lembrete'] === '1' && $ajustes['auto_lembrete_ultimo_dia'] !== $hoje
            && $horaAgora >= (crmHoraValida($ajustes['auto_lembrete_hora']) ?? '10:00')) {
            $dias = max(0, min(7, (int) $ajustes['auto_lembrete_dias']));
            $data = (clone $agora)->modify('+' . $dias . ' days')->format('Y-m-d');
            $template = crmTemplateFinalidade($pdo, 'lembrete');
            if ($template === null) {
                $linhas[] = 'Lembrete automático: nenhum modelo de lembrete aprovado escolhido.';
            } else {
                $destinos = crmSomenteSemAviso(crmDestinosLembrete($pdo, $data, null, true));
                $lote = crmCriarLote($pdo, 'lembrete', 'Lembrete automático das reservas de ' . crmDataCurta($data), $template, $destinos, $autor, true);
                $linhas[] = 'Lembrete automático (' . crmDataCurta($data) . '): '
                    . ($lote['ok'] ? $lote['total'] . ' na fila' . crmTextoPulados($lote['pulados']) . '.' : $lote['erro']);
            }
            crmSalvarAjustes($pdo, ['auto_lembrete_ultimo_dia' => $hoje]);
        }

        // Parabéns no dia do aniversário (padrão: às 09:00).
        if ($ajustes['auto_aniversario'] === '1' && $ajustes['auto_aniversario_ultimo_dia'] !== $hoje
            && $horaAgora >= (crmHoraValida($ajustes['auto_aniversario_hora']) ?? '09:00')) {
            $template = crmTemplateFinalidade($pdo, 'aniversario');
            if ($template === null) {
                $linhas[] = 'Parabéns automático: nenhum modelo de aniversário aprovado escolhido.';
            } else {
                $destinos = crmSomenteSemAviso(crmDestinosAniversario($pdo, 'hoje', null, null));
                $lote = crmCriarLote($pdo, 'aniversario', 'Parabéns automático de ' . crmDataCurta($hoje), $template, $destinos, $autor, true);
                $linhas[] = 'Parabéns automático: ' . ($lote['ok'] ? $lote['total'] . ' na fila' . crmTextoPulados($lote['pulados']) . '.' : $lote['erro']);
            }
            crmSalvarAjustes($pdo, ['auto_aniversario_ultimo_dia' => $hoje]);
        }

        // Pesquisa de satisfação das reservas de ontem (padrão: às 11:00).
        if ($ajustes['auto_pesquisa'] === '1' && $ajustes['auto_pesquisa_ultimo_dia'] !== $hoje
            && $horaAgora >= (crmHoraValida($ajustes['auto_pesquisa_hora']) ?? '11:00')) {
            $template = crmTemplateFinalidade($pdo, 'pesquisa');
            if ($template === null) {
                $linhas[] = 'Pesquisa automática: nenhum modelo de pesquisa aprovado escolhido.';
            } else {
                $ontem = (clone $agora)->modify('-1 day')->format('Y-m-d');
                $destinos = crmSomenteSemAviso(crmDestinosPesquisa($pdo, $ontem, null));
                $lote = crmCriarLote($pdo, 'pesquisa', 'Pesquisa automática das reservas de ' . crmDataCurta($ontem), $template, $destinos, $autor, true);
                $linhas[] = 'Pesquisa automática (' . crmDataCurta($ontem) . '): '
                    . ($lote['ok'] ? $lote['total'] . ' na fila' . crmTextoPulados($lote['pulados']) . '.' : $lote['erro']);
            }
            crmSalvarAjustes($pdo, ['auto_pesquisa_ultimo_dia' => $hoje]);
        }

        // Mensagens agendadas nas conversas.
        $agendadas = crmProcessarAgendadas($pdo, 50);
        if ($agendadas['enviadas'] + $agendadas['falhas'] + $agendadas['canceladas'] > 0) {
            $linhas[] = 'Mensagens agendadas: ' . $agendadas['enviadas'] . ' enviada(s), ' . $agendadas['falhas'] . ' com falha, '
                . $agendadas['canceladas'] . ' cancelada(s).';
        }

        // Retornos do funil que vencem hoje (ou estão atrasados): um aviso por dia.
        if ($ajustes['funil_aviso'] === '1' && $horaAgora >= (crmHoraValida($ajustes['funil_aviso_hora']) ?? '09:00')) {
            $avisados = crmFunilAvisarRetornos($pdo);
            if ($avisados > 0) {
                $linhas[] = 'Funil: aviso de ' . $avisados . ' retorno(s) para hoje.';
            }
        }

        $travados = crmLiberarTravados($pdo);
        if ($travados > 0) {
            $linhas[] = $travados . ' envio(s) interrompido(s) no meio foram marcados como falha (confira antes de reenviar).';
        }

        $fila = crmProcessarEnvios($pdo, null, 300, $tempoMaximo);
        if ($fila['processados'] > 0 || $fila['pendentes'] > 0) {
            $linhas[] = 'Fila de envios: ' . $fila['enviados'] . ' enviado(s), ' . $fila['falhas'] . ' com falha'
                . ($fila['pendentes'] > 0 ? ', ' . $fila['pendentes'] . ' ainda na fila' : '')
                . ($fila['parado'] !== null ? ' (' . $fila['parado'] . ')' : '') . '.';
        }

        crmLimparEventosAntigos($pdo);

        if ($linhas === []) {
            $linhas[] = 'Nada a fazer agora.';
        }
        crmSalvarAjustes($pdo, [
            'cron_ultima_execucao' => $agora->format('Y-m-d H:i:s'),
            'cron_ultimo_resumo' => mb_substr(implode(' ', $linhas), 0, 500),
        ]);
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('crm_automacoes')");
    }

    return $linhas;
}

function crmTextoPulados(array $pulados): string
{
    if ($pulados === []) {
        return '';
    }

    $partes = [];
    foreach ($pulados as $motivo => $quantidade) {
        $partes[] = $quantidade . ' ' . mb_strtolower($motivo);
    }

    return ' (fora: ' . implode(', ', $partes) . ')';
}
