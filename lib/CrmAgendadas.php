<?php
// Mensagens agendadas para uma conversa específica (ex.: mandar amanhã às 10h).
// - Suporta texto livre (dentro do prazo de resposta na hora do envio) e modelo aprovado (só WhatsApp,
//   que funciona mesmo depois das 24 h).
// - Opção "Cancelar se o cliente responder antes": evita mandar uma cobrança ou lembrete se a pessoa já escreveu.
// - Processadas por crmProcessarAgendadas(), chamado pelo cron (crmRodarAutomacoes).
// Não depende de sessão nem do auth.php.

const CRM_AGENDADA_STATUS = [
    'pendente' => 'Agendada',
    'enviando' => 'Enviando',
    'enviada' => 'Enviada',
    'falhou' => 'Falhou',
    'cancelada' => 'Cancelada',
];

/**
 * Agenda uma mensagem na conversa. $dados: texto, template_id (opcional), variaveis (array),
 * enviar_em ('Y-m-d H:i' ou 'Y-m-d\TH:i'), cancelar_se_responder (bool).
 * Devolve ['ok' => bool, 'erro' => ?string, 'id' => ?int, 'aviso_janela' => ?string].
 */
function crmAgendarMensagem(PDO $pdo, array $conversa, array $dados, array $autor): array
{
    $falha = fn (string $erro) => ['ok' => false, 'erro' => $erro, 'id' => null, 'aviso_janela' => null];

    if (!empty($conversa['descadastrado'])) {
        return $falha('Este contato pediu para não receber mensagens.');
    }

    $fuso = new DateTimeZone(CRM_FUSO);
    $agora = new DateTime('now', $fuso);
    $quandoRaw = str_replace('T', ' ', trim((string) ($dados['enviar_em'] ?? '')));
    if (!preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})(?::(\d{2}))?$/', $quandoRaw, $m)) {
        return $falha('Informe a data e o horário para enviar.');
    }
    $quando = DateTime::createFromFormat('!Y-m-d H:i:s', $m[1] . ' ' . $m[2] . ':00', $fuso);
    if (!$quando || $quando->format('Y-m-d H:i') !== $m[1] . ' ' . $m[2]) {
        return $falha('Data ou horário inválido.');
    }
    if ($quando <= $agora) {
        return $falha('Escolha um horário no futuro.');
    }
    if ($quando > (clone $agora)->modify('+180 days')) {
        return $falha('O agendamento máximo é de 180 dias.');
    }

    $templateId = (int) ($dados['template_id'] ?? 0);
    $variaveis = null;
    $texto = '';
    $avisoJanela = null;

    if ($templateId > 0) {
        if ($conversa['canal'] !== 'whatsapp') {
            return $falha('Modelos aprovados existem só no WhatsApp.');
        }
        $template = crmBuscarTemplate($pdo, $templateId);
        if ($template === null || $template['status'] !== 'APPROVED' || empty($template['suportado'])) {
            return $falha('Escolha um modelo aprovado.');
        }
        $listaVar = array_map(fn ($v) => crmVariavelTemplate((string) $v), array_values((array) ($dados['variaveis'] ?? [])));
        $qtd = (int) $template['variaveis'];
        if (count($listaVar) < $qtd || in_array('', array_slice($listaVar, 0, $qtd), true)) {
            return $falha('Preencha todas as variáveis do modelo.');
        }
        $listaVar = array_slice($listaVar, 0, $qtd);
        $variaveis = json_encode($listaVar, JSON_UNESCAPED_UNICODE);
        $texto = crmRenderizarTemplate((string) $template['corpo'], $listaVar);
    } else {
        $templateId = null;
        $limite = $conversa['canal'] === 'whatsapp' ? CRM_LIMITE_TEXTO_WHATSAPP : CRM_LIMITE_TEXTO_PAGINA;
        $texto = crmLimparTexto((string) ($dados['texto'] ?? ''), 100000);
        if ($texto === '') {
            return $falha('Escreva a mensagem que deseja agendar.');
        }
        if (mb_strlen($texto, 'UTF-8') > $limite) {
            return $falha('A mensagem passou de ' . $limite . ' caracteres.');
        }

        // Avisa se no horário agendado a janela de 24 h provavelmente já vai ter fechado.
        $janela = crmJanela($conversa);
        if ($janela['ate'] === null || $quando->format('Y-m-d H:i:s') >= $janela['ate']) {
            $avisoJanela = $conversa['canal'] === 'whatsapp'
                ? 'Atenção: nesse horário o prazo de 24 h terá fechado. Se o cliente não escrever antes, a Meta recusará o texto livre (para garantir, agende um modelo aprovado).'
                : 'Atenção: nesse horário o prazo de resposta terá fechado.';
        }
    }

    $cancelarSeResponder = !empty($dados['cancelar_se_responder']) ? 1 : 0;
    $enviarEm = $quando->format('Y-m-d H:i:s');

    $pdo->prepare(
        'INSERT INTO crm_agendadas (conversa_id, texto, template_id, variaveis, enviar_em, cancelar_se_responder, status, criado_por_id, criado_por_nome, criado_em)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        (int) $conversa['id'],
        $texto,
        $templateId,
        $variaveis,
        $enviarEm,
        $cancelarSeResponder,
        'pendente',
        $autor['id'] ?? null,
        mb_substr((string) ($autor['nome'] ?? ''), 0, 100),
        crmAgora(),
    ]);
    $id = (int) $pdo->lastInsertId();

    crmMensagemSistema($pdo, $conversa, ($autor['nome'] ?? 'CRM') . ' agendou uma mensagem para ' . crmFormatarDataHora($enviarEm)
        . ($cancelarSeResponder ? ' (cancela se o cliente responder antes)' : '') . '.');
    Logger::audit('crm_mensagem_agendada', ['agendada_id' => $id, 'conversa_id' => (int) $conversa['id'], 'enviar_em' => $enviarEm]);

    return ['ok' => true, 'erro' => null, 'id' => $id, 'aviso_janela' => $avisoJanela];
}

/** Mensagens agendadas pendentes da conversa (da mais próxima para a mais longe) + falhas recentes (48 h). */
function crmAgendadasDaConversa(PDO $pdo, int $conversaId): array
{
    $recente = crmAgoraDt()->modify('-48 hours')->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare(
        "SELECT a.*, t.nome AS template_nome
         FROM crm_agendadas a LEFT JOIN crm_templates t ON t.id = a.template_id
         WHERE a.conversa_id = ? AND (a.status IN ('pendente', 'enviando') OR (a.status = 'falhou' AND a.tentado_em >= ?))
         ORDER BY a.status <> 'pendente', a.enviar_em ASC
         LIMIT 20"
    );
    $stmt->execute([$conversaId, $recente]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Total de mensagens agendadas pendentes em todas as conversas (para o painel do dia). */
function crmAgendadasPendentesTotal(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM crm_agendadas WHERE status = 'pendente'")->fetchColumn();
}

/** Cancela uma mensagem agendada pendente. */
function crmCancelarAgendada(PDO $pdo, int $id, int $conversaId, array $autor): bool
{
    $stmt = $pdo->prepare("UPDATE crm_agendadas SET status = 'cancelada', erro = ? WHERE id = ? AND conversa_id = ? AND status = 'pendente'");
    $stmt->execute(['Cancelada por ' . mb_substr((string) ($autor['nome'] ?? 'equipe'), 0, 80) . '.', $id, $conversaId]);
    if ($stmt->rowCount() === 0) {
        return false;
    }

    $conversa = crmBuscarConversa($pdo, $conversaId);
    if ($conversa !== null) {
        crmMensagemSistema($pdo, $conversa, ($autor['nome'] ?? 'CRM') . ' cancelou uma mensagem agendada.');
    }
    Logger::audit('crm_agendada_cancelada', ['agendada_id' => $id, 'conversa_id' => $conversaId]);

    return true;
}

/**
 * Envia as mensagens agendadas cujo horário já chegou (chamado pelo cron).
 * Reserva cada linha antes de enviar para não duplicar entre execuções simultâneas.
 */
function crmProcessarAgendadas(PDO $pdo, int $limite = 50): array
{
    $agora = crmAgora();
    $resumo = ['enviadas' => 0, 'falhas' => 0, 'canceladas' => 0];

    // Libera alguma que travou "enviando" há mais de 10 minutos.
    $limiteTravada = crmAgoraDt()->modify('-10 minutes')->format('Y-m-d H:i:s');
    $pdo->prepare("UPDATE crm_agendadas SET status = 'falhou', erro = 'Envio interrompido no meio.' WHERE status = 'enviando' AND tentado_em < ?")
        ->execute([$limiteTravada]);

    $reservar = $pdo->prepare("UPDATE crm_agendadas SET status = 'enviando', tentado_em = ? WHERE id = ? AND status = 'pendente'");
    $finalizar = $pdo->prepare('UPDATE crm_agendadas SET status = ?, erro = ?, mensagem_id = ?, enviado_em = ? WHERE id = ?');

    $pendentes = $pdo->prepare("SELECT id FROM crm_agendadas WHERE status = 'pendente' AND enviar_em <= ? ORDER BY enviar_em ASC, id ASC LIMIT " . (int) $limite);
    $pendentes->execute([$agora]);

    foreach ($pendentes->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $id = (int) $id;
        $reservar->execute([crmAgora(), $id]);
        if ($reservar->rowCount() === 0) {
            continue;
        }

        $stmt = $pdo->prepare('SELECT * FROM crm_agendadas WHERE id = ?');
        $stmt->execute([$id]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$item) {
            continue;
        }

        $conversa = crmBuscarConversa($pdo, (int) $item['conversa_id']);
        if ($conversa === null) {
            $finalizar->execute(['cancelada', 'Conversa não encontrada.', null, null, $id]);
            $resumo['canceladas']++;
            continue;
        }
        if (!empty($conversa['descadastrado'])) {
            $finalizar->execute(['cancelada', 'O contato pediu para não receber mensagens.', null, null, $id]);
            $resumo['canceladas']++;
            continue;
        }
        if (!empty($item['cancelar_se_responder']) && !empty($conversa['ultima_msg_cliente_em']) && $conversa['ultima_msg_cliente_em'] > $item['criado_em']) {
            $finalizar->execute(['cancelada', 'Cancelada porque o cliente respondeu antes do horário.', null, null, $id]);
            crmMensagemSistema($pdo, $conversa, 'Mensagem agendada cancelada sozinha: o cliente respondeu antes do horário.');
            $resumo['canceladas']++;
            continue;
        }

        $autor = [
            'id' => $item['criado_por_id'] !== null ? (int) $item['criado_por_id'] : null,
            'nome' => (string) ($item['criado_por_nome'] ?: CRM_AUTOR_AUTOMATICO),
        ];

        if (!empty($item['template_id'])) {
            $template = crmBuscarTemplate($pdo, (int) $item['template_id']);
            if ($template === null) {
                $finalizar->execute(['falhou', 'O modelo agendado não existe mais.', null, null, $id]);
                $resumo['falhas']++;
                continue;
            }
            $variaveis = json_decode((string) $item['variaveis'], true);
            $resultado = crmEnviarTemplate($pdo, $conversa, $template, is_array($variaveis) ? $variaveis : [], $autor);
        } else {
            $resultado = crmEnviarTexto($pdo, $conversa, (string) $item['texto'], $autor);
        }

        if ($resultado['ok']) {
            $finalizar->execute(['enviada', null, $resultado['mensagem_id'], crmAgora(), $id]);
            $resumo['enviadas']++;
        } else {
            $erro = mb_substr((string) ($resultado['erro'] ?: 'Não foi possível enviar.'), 0, 255);
            $finalizar->execute(['falhou', $erro, $resultado['mensagem_id'], null, $id]);
            crmMensagemSistema($pdo, $conversa, 'ATENÇÃO: a mensagem agendada para ' . crmFormatarDataHora((string) $item['enviar_em']) . ' falhou (' . $erro . ').');
            $resumo['falhas']++;
        }
    }

    return $resumo;
}
