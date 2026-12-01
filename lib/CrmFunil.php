<?php
// Funil de eventos e orçamentos (crm-funil.php e bloco "Eventos e orçamentos" da ficha da conversa).
// - Cada oportunidade é um pedido de evento (aniversário, confraternização, casamento...), com valor,
//   data do evento, número de pessoas e um lembrete de retorno ("ligar de volta dia 10").
// - Etapas: Novo contato → Orçamento enviado → Negociando → Fechado ou Perdido.
// - Fechar ou perder grava o resultado em crm_vendas (entra nos relatórios); voltar para uma etapa
//   aberta, ou excluir a oportunidade, tira o resultado.
// - O lembrete de retorno aparece no funil e no painel do dia, e gera um aviso no celular/computador
//   no dia (crmFunilAvisarRetornos, chamado pelo cron).
// Não depende de sessão nem do auth.php (o cron também usa).

const CRM_FUNIL_ETAPAS = [
    'novo' => 'Novo contato',
    'orcamento' => 'Orçamento enviado',
    'negociando' => 'Negociando',
    'fechado' => 'Fechado',
    'perdido' => 'Perdido',
];
const CRM_FUNIL_ETAPAS_ABERTAS = ['novo', 'orcamento', 'negociando'];

const CRM_FUNIL_TIPOS = [
    'aniversario' => 'Aniversário',
    'confraternizacao' => 'Confraternização',
    'casamento' => 'Casamento',
    'corporativo' => 'Evento de empresa',
    'outro' => 'Outro evento',
];

const CRM_FUNIL_DIAS_ENCERRADOS = 90; // fechados e perdidos mais antigos só aparecem em "Mostrar tudo"

function crmFunilBuscar(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM crm_oportunidades WHERE id = ?');
    $stmt->execute([$id]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** 'Y-m-d' válida ou null. */
function crmFunilData(string $data): ?string
{
    $data = trim($data);

    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $data, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $data : null;
}

/** Valida os campos do formulário. Devolve [dados limpos, erro ou null]. */
function crmFunilValidar(array $dados): array
{
    $limpo = [
        'nome' => trim(mb_substr(crmLimparTexto((string) ($dados['nome'] ?? ''), 200), 0, 100)),
        'telefone' => trim(mb_substr(crmLimparTexto((string) ($dados['telefone'] ?? ''), 40), 0, 20)),
        'churrascaria' => in_array($dados['churrascaria'] ?? '', CRM_CASAS, true) ? $dados['churrascaria'] : null,
        'tipo' => array_key_exists($dados['tipo'] ?? '', CRM_FUNIL_TIPOS) ? $dados['tipo'] : 'outro',
        'valor' => crmValorBr((string) ($dados['valor'] ?? '0')),
        'data_evento' => crmFunilData((string) ($dados['data_evento'] ?? '')),
        'pessoas' => (int) ($dados['pessoas'] ?? 0),
        'retorno_em' => crmFunilData((string) ($dados['retorno_em'] ?? '')),
        'retorno_nota' => trim(mb_substr(crmLimparTexto((string) ($dados['retorno_nota'] ?? ''), 200), 0, 200)),
        'observacao' => crmLimparTexto((string) ($dados['observacao'] ?? ''), 2000),
    ];

    $erro = null;
    if ($limpo['nome'] === '') {
        $erro = 'Informe o nome do cliente ou da empresa.';
    } elseif ($limpo['telefone'] !== '' && crmChaveTelefone($limpo['telefone']) === null) {
        $erro = 'Informe o telefone com DDD (ou deixe em branco).';
    } elseif ($limpo['valor'] < 0 || $limpo['valor'] > 9999999) {
        $erro = 'Valor inválido.';
    } elseif ($limpo['pessoas'] < 0 || $limpo['pessoas'] > 5000) {
        $erro = 'Número de pessoas inválido.';
    } elseif (trim((string) ($dados['data_evento'] ?? '')) !== '' && $limpo['data_evento'] === null) {
        $erro = 'Data do evento inválida.';
    } elseif (trim((string) ($dados['retorno_em'] ?? '')) !== '' && $limpo['retorno_em'] === null) {
        $erro = 'Data de retorno inválida.';
    }

    return [$limpo, $erro];
}

/** Pessoa da equipe ativa pelo id, para ser responsável. */
function crmFunilResponsavel(PDO $pdo, int $id): ?array
{
    if ($id < 1) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT id, nome FROM funcionarios WHERE id = ? AND ativo = 1');
    $stmt->execute([$id]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Cria ($id null) ou edita uma oportunidade. $dados também aceita conversa_id, etapa (só na criação),
 * motivo_perda e responsavel_id. Devolve ['ok' => bool, 'erro' => ?string, 'id' => ?int].
 */
function crmFunilSalvar(PDO $pdo, array $dados, array $autor, ?int $id = null): array
{
    [$limpo, $erro] = crmFunilValidar($dados);
    if ($erro !== null) {
        return ['ok' => false, 'erro' => $erro, 'id' => null];
    }

    $atual = null;
    if ($id !== null) {
        $atual = crmFunilBuscar($pdo, $id);
        if ($atual === null) {
            return ['ok' => false, 'erro' => 'Oportunidade não encontrada.', 'id' => null];
        }
    }

    $conversaId = $atual !== null ? (int) ($atual['conversa_id'] ?? 0) : (int) ($dados['conversa_id'] ?? 0);
    $conversa = $conversaId > 0 ? crmBuscarConversa($pdo, $conversaId) : null;
    if ($conversa === null && $limpo['telefone'] !== '') {
        $conversa = crmConversaPorTelefone($pdo, $limpo['telefone']);
    }
    $cliente = $limpo['telefone'] !== '' ? crmBuscarClientePorTelefone($pdo, $limpo['telefone']) : null;
    $clienteId = $cliente !== null ? (int) $cliente['id'] : ($conversa !== null && $conversa['cliente_id'] !== null ? (int) $conversa['cliente_id'] : null);

    $responsavelId = array_key_exists('responsavel_id', $dados) ? (int) $dados['responsavel_id'] : null;
    if ($responsavelId === null) {
        $responsavel = $atual !== null
            ? ($atual['responsavel_id'] !== null ? ['id' => (int) $atual['responsavel_id'], 'nome' => $atual['responsavel_nome']] : null)
            : (!empty($autor['id']) ? ['id' => (int) $autor['id'], 'nome' => $autor['nome']] : null);
    } else {
        $responsavel = crmFunilResponsavel($pdo, $responsavelId);
    }

    $agora = crmAgora();
    $campos = [
        'conversa_id' => $conversa !== null ? (int) $conversa['id'] : null,
        'cliente_id' => $clienteId,
        'nome' => $limpo['nome'],
        'telefone' => $limpo['telefone'] !== '' ? $limpo['telefone'] : null,
        'churrascaria' => $limpo['churrascaria'],
        'tipo' => $limpo['tipo'],
        'valor' => $limpo['valor'],
        'data_evento' => $limpo['data_evento'],
        'pessoas' => $limpo['pessoas'] > 0 ? $limpo['pessoas'] : null,
        'retorno_em' => $limpo['retorno_em'],
        'retorno_nota' => $limpo['retorno_nota'] !== '' ? $limpo['retorno_nota'] : null,
        'observacao' => $limpo['observacao'] !== '' ? $limpo['observacao'] : null,
        'responsavel_id' => $responsavel !== null ? (int) $responsavel['id'] : null,
        'responsavel_nome' => $responsavel !== null ? mb_substr((string) $responsavel['nome'], 0, 100) : null,
        'atualizado_em' => $agora,
    ];

    if ($atual === null) {
        $campos['etapa'] = 'novo';
        $campos['criado_por_nome'] = mb_substr((string) ($autor['nome'] ?? ''), 0, 100);
        $campos['criado_em'] = $agora;
        $campos['etapa_em'] = $agora;
        $colunas = array_keys($campos);
        $pdo->prepare('INSERT INTO crm_oportunidades (' . implode(', ', $colunas) . ') VALUES (' . implode(', ', array_fill(0, count($colunas), '?')) . ')')
            ->execute(array_values($campos));
        $id = (int) $pdo->lastInsertId();
        if ($conversa !== null) {
            crmMensagemSistema($pdo, $conversa, ($autor['nome'] ?? 'CRM') . ' abriu um orçamento no funil: ' . crmFunilDescricao($campos) . '.');
        }
        Logger::audit('crm_oportunidade_criada', ['oportunidade_id' => $id, 'conversa_id' => $campos['conversa_id']]);

        $etapa = (string) ($dados['etapa'] ?? 'novo');
        if ($etapa !== 'novo' && array_key_exists($etapa, CRM_FUNIL_ETAPAS)) {
            $movida = crmFunilMover($pdo, $id, $etapa, $autor, (string) ($dados['motivo_perda'] ?? ''));
            if (!$movida['ok']) {
                return ['ok' => false, 'erro' => 'Orçamento criado em "Novo contato". ' . $movida['erro'], 'id' => $id];
            }
        }

        return ['ok' => true, 'erro' => null, 'id' => $id];
    }

    // Retorno remarcado: o aviso do dia volta a valer.
    if ($campos['retorno_em'] !== $atual['retorno_em']) {
        $campos['retorno_avisado_em'] = null;
    }
    $atribuicoes = implode(', ', array_map(fn ($coluna) => $coluna . ' = ?', array_keys($campos)));
    $pdo->prepare('UPDATE crm_oportunidades SET ' . $atribuicoes . ' WHERE id = ?')->execute(array_merge(array_values($campos), [$id]));

    // Resultado já registrado acompanha a edição.
    if ($atual['venda_id'] !== null) {
        $pdo->prepare('UPDATE crm_vendas SET conversa_id = ?, valor = IF(resultado = \'ganha\', ?, 0), pessoas = ?, churrascaria = ?, descricao = ? WHERE id = ?')
            ->execute([$campos['conversa_id'], $campos['valor'], $campos['pessoas'], $campos['churrascaria'], mb_substr(crmFunilDescricao($campos), 0, 200), (int) $atual['venda_id']]);
    }

    return ['ok' => true, 'erro' => null, 'id' => $id];
}

/** "Confraternização · 15/12 · 40 pessoas · R$ 3.200,00". */
function crmFunilDescricao(array $oportunidade): string
{
    $partes = [CRM_FUNIL_TIPOS[$oportunidade['tipo'] ?? ''] ?? 'Evento'];
    if (!empty($oportunidade['data_evento'])) {
        $partes[] = crmDataCurta((string) $oportunidade['data_evento']);
    }
    if (!empty($oportunidade['pessoas'])) {
        $partes[] = (int) $oportunidade['pessoas'] . ' pessoa(s)';
    }
    if ((float) ($oportunidade['valor'] ?? 0) > 0) {
        $partes[] = 'R$ ' . number_format((float) $oportunidade['valor'], 2, ',', '.');
    }

    return implode(' · ', $partes);
}

/**
 * Muda a etapa. "Perdido" pede o motivo (chaves de CRM_MOTIVOS_PERDA). Devolve ['ok' => bool, 'erro' => ?string, 'mudou' => bool].
 */
function crmFunilMover(PDO $pdo, int $id, string $etapa, array $autor, string $motivo = ''): array
{
    $falha = fn (string $erro) => ['ok' => false, 'erro' => $erro, 'mudou' => false];

    if (!array_key_exists($etapa, CRM_FUNIL_ETAPAS)) {
        return $falha('Etapa inválida.');
    }
    $oportunidade = crmFunilBuscar($pdo, $id);
    if ($oportunidade === null) {
        return $falha('Oportunidade não encontrada.');
    }
    if ($oportunidade['etapa'] === $etapa) {
        return ['ok' => true, 'erro' => null, 'mudou' => false];
    }
    if ($etapa === 'perdido' && !array_key_exists($motivo, CRM_MOTIVOS_PERDA)) {
        return $falha('Escolha o motivo da perda.');
    }

    $agora = crmAgora();
    // Só muda se ninguém mudou antes (duas abas não registram a venda duas vezes).
    $mover = $pdo->prepare('UPDATE crm_oportunidades SET etapa = ?, etapa_em = ?, atualizado_em = ?, motivo_perda = ? WHERE id = ? AND etapa = ?');
    $mover->execute([$etapa, $agora, $agora, $etapa === 'perdido' ? $motivo : null, $id, $oportunidade['etapa']]);
    if ($mover->rowCount() === 0) {
        return $falha('Esta oportunidade foi alterada em outra tela. Atualize a página.');
    }

    if ($oportunidade['venda_id'] !== null) {
        $pdo->prepare('DELETE FROM crm_vendas WHERE id = ?')->execute([(int) $oportunidade['venda_id']]);
        $pdo->prepare('UPDATE crm_oportunidades SET venda_id = NULL WHERE id = ?')->execute([$id]);
    }

    if ($etapa === 'fechado' || $etapa === 'perdido') {
        $ganha = $etapa === 'fechado';
        $pdo->prepare(
            'INSERT INTO crm_vendas (conversa_id, resultado, tipo, descricao, valor, pessoas, motivo, churrascaria, reserva_id, automatica,
                funcionario_id, funcionario_nome, criado_em)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, 0, ?, ?, ?)'
        )->execute([
            $oportunidade['conversa_id'],
            $ganha ? 'ganha' : 'perdida',
            $ganha ? 'evento' : null,
            mb_substr(crmFunilDescricao($oportunidade), 0, 200),
            $ganha ? (float) $oportunidade['valor'] : 0,
            $oportunidade['pessoas'],
            $ganha ? null : $motivo,
            $oportunidade['churrascaria'],
            $autor['id'] ?? null,
            mb_substr((string) ($autor['nome'] ?? ''), 0, 100),
            $agora,
        ]);
        $vendaId = (int) $pdo->lastInsertId();
        // Encerrada a negociação, o lembrete de retorno não faz mais sentido.
        $pdo->prepare('UPDATE crm_oportunidades SET venda_id = ?, retorno_em = NULL, retorno_nota = NULL WHERE id = ?')->execute([$vendaId, $id]);
    }

    $conversa = $oportunidade['conversa_id'] !== null ? crmBuscarConversa($pdo, (int) $oportunidade['conversa_id']) : null;
    if ($conversa !== null) {
        crmMensagemSistema($pdo, $conversa, ($autor['nome'] ?? 'CRM') . ' moveu o orçamento (' . (CRM_FUNIL_TIPOS[$oportunidade['tipo']] ?? 'Evento') . ') para "'
            . CRM_FUNIL_ETAPAS[$etapa] . '"' . ($etapa === 'perdido' ? ': ' . CRM_MOTIVOS_PERDA[$motivo] : '') . '.');
    }
    Logger::audit('crm_oportunidade_movida', ['oportunidade_id' => $id, 'de' => $oportunidade['etapa'], 'para' => $etapa]);

    return ['ok' => true, 'erro' => null, 'mudou' => true];
}

/** "Feito o retorno": tira o lembrete ou remarca para outra data. */
function crmFunilRemarcarRetorno(PDO $pdo, int $id, ?string $data, array $autor): bool
{
    $oportunidade = crmFunilBuscar($pdo, $id);
    if ($oportunidade === null) {
        return false;
    }
    $pdo->prepare('UPDATE crm_oportunidades SET retorno_em = ?, retorno_nota = IF(? IS NULL, NULL, retorno_nota), retorno_avisado_em = NULL, atualizado_em = ? WHERE id = ?')
        ->execute([$data, $data, crmAgora(), $id]);
    $conversa = $oportunidade['conversa_id'] !== null ? crmBuscarConversa($pdo, (int) $oportunidade['conversa_id']) : null;
    if ($conversa !== null) {
        crmMensagemSistema($pdo, $conversa, $data === null
            ? ($autor['nome'] ?? 'CRM') . ' marcou o retorno como feito' . ($oportunidade['retorno_nota'] ? ' (' . $oportunidade['retorno_nota'] . ')' : '') . '.'
            : ($autor['nome'] ?? 'CRM') . ' remarcou o retorno para ' . crmDataCurta($data) . '.');
    }

    return true;
}

function crmFunilExcluir(PDO $pdo, int $id, array $autor): bool
{
    $oportunidade = crmFunilBuscar($pdo, $id);
    if ($oportunidade === null) {
        return false;
    }
    if ($oportunidade['venda_id'] !== null) {
        $pdo->prepare('DELETE FROM crm_vendas WHERE id = ?')->execute([(int) $oportunidade['venda_id']]);
    }
    $pdo->prepare('DELETE FROM crm_oportunidades WHERE id = ?')->execute([$id]);
    $conversa = $oportunidade['conversa_id'] !== null ? crmBuscarConversa($pdo, (int) $oportunidade['conversa_id']) : null;
    if ($conversa !== null) {
        crmMensagemSistema($pdo, $conversa, ($autor['nome'] ?? 'CRM') . ' excluiu um orçamento do funil: ' . crmFunilDescricao($oportunidade) . '.');
    }
    Logger::audit('crm_oportunidade_excluida', ['oportunidade_id' => $id]);

    return true;
}

/**
 * Oportunidades do funil, por etapa. $filtros: casa (nome ou null; as sem casa sempre aparecem), tipo,
 * responsavel (id), busca e tudo (inclui encerradas antigas).
 */
function crmFunilListar(PDO $pdo, array $filtros): array
{
    $where = ['1 = 1'];
    $parametros = [];
    if (!empty($filtros['casa'])) {
        $where[] = '(o.churrascaria = ? OR o.churrascaria IS NULL)';
        $parametros[] = $filtros['casa'];
    }
    if (array_key_exists($filtros['tipo'] ?? '', CRM_FUNIL_TIPOS)) {
        $where[] = 'o.tipo = ?';
        $parametros[] = $filtros['tipo'];
    }
    if (!empty($filtros['responsavel'])) {
        $where[] = 'o.responsavel_id = ?';
        $parametros[] = (int) $filtros['responsavel'];
    }
    if (($filtros['busca'] ?? '') !== '') {
        $like = '%' . addcslashes($filtros['busca'], '%_\\') . '%';
        $digitos = crmSoDigitos($filtros['busca']);
        $where[] = "(o.nome LIKE ? OR o.observacao LIKE ? OR o.retorno_nota LIKE ? OR (? <> '' AND " . crmSqlDigitos('o.telefone') . ' LIKE ?))';
        array_push($parametros, $like, $like, $like, $digitos, '%' . $digitos . '%');
    }
    if (empty($filtros['tudo'])) {
        $where[] = "(o.etapa IN ('novo', 'orcamento', 'negociando') OR o.etapa_em >= ?)";
        $parametros[] = crmAgoraDt()->modify('-' . CRM_FUNIL_DIAS_ENCERRADOS . ' days')->format('Y-m-d 00:00:00');
    }

    // Abertas: primeiro quem tem retorno mais urgente, depois o evento mais próximo. Encerradas: a mais recente.
    $stmt = $pdo->prepare(
        'SELECT o.* FROM crm_oportunidades o WHERE ' . implode(' AND ', $where) . "
         ORDER BY CASE WHEN o.etapa IN ('fechado', 'perdido') THEN o.etapa_em END DESC,
            o.retorno_em IS NULL, o.retorno_em, o.data_evento IS NULL, o.data_evento, o.id DESC
         LIMIT 600"
    );
    $stmt->execute($parametros);

    $porEtapa = array_fill_keys(array_keys(CRM_FUNIL_ETAPAS), []);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $porEtapa[$linha['etapa']][] = $linha;
    }

    return $porEtapa;
}

/** Oportunidades abertas com retorno para hoje ou atrasado, da mais atrasada para a mais nova. */
function crmFunilRetornos(PDO $pdo, ?string $casa = null, int $limite = 50): array
{
    $sql = "SELECT * FROM crm_oportunidades WHERE etapa IN ('novo', 'orcamento', 'negociando') AND retorno_em IS NOT NULL AND retorno_em <= ?";
    $parametros = [crmHojeYmd()];
    if ($casa !== null) {
        $sql .= ' AND (churrascaria = ? OR churrascaria IS NULL)';
        $parametros[] = $casa;
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY retorno_em, id LIMIT ' . (int) $limite);
    $stmt->execute($parametros);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** As oportunidades de uma conversa (ligadas a ela ou ao mesmo telefone), abertas primeiro. */
function crmFunilDaConversa(PDO $pdo, array $conversa, string $telefone = ''): array
{
    $stmt = $pdo->prepare(
        "SELECT * FROM crm_oportunidades WHERE conversa_id = ?
         ORDER BY etapa IN ('fechado', 'perdido'), atualizado_em DESC"
    );
    $stmt->execute([(int) $conversa['id']]);
    $lista = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $chave = $telefone !== '' ? crmChaveTelefone($telefone) : null;
    if ($chave !== null) {
        $porTelefone = $pdo->prepare('SELECT * FROM crm_oportunidades WHERE conversa_id IS NULL AND RIGHT(' . crmSqlDigitos('telefone') . ', 8) = ?');
        $porTelefone->execute([substr($chave, -8)]);
        foreach ($porTelefone->fetchAll(PDO::FETCH_ASSOC) as $linha) {
            if (crmChaveTelefone((string) $linha['telefone']) === $chave) {
                $lista[] = $linha;
            }
        }
    }

    return $lista;
}

/**
 * Aviso no celular/computador dos retornos de hoje ou atrasados: um por oportunidade por dia, para o
 * responsável (ou para todos que ligaram o aviso). Devolve quantas oportunidades foram marcadas.
 */
function crmFunilAvisarRetornos(PDO $pdo): int
{
    $hoje = crmHojeYmd();
    $marcar = $pdo->prepare('UPDATE crm_oportunidades SET retorno_avisado_em = ? WHERE id = ? AND (retorno_avisado_em IS NULL OR retorno_avisado_em < ?)');
    $total = 0;

    foreach (crmFunilRetornos($pdo, null, 30) as $oportunidade) {
        $marcar->execute([$hoje, (int) $oportunidade['id'], $hoje]);
        if ($marcar->rowCount() === 0) {
            continue;
        }
        $total++;
        $responsavel = (int) ($oportunidade['responsavel_id'] ?? 0);
        $inscricoes = crmPushInscricoes($pdo, $responsavel > 0 ? $responsavel : null);
        if ($inscricoes === []) {
            continue;
        }
        try {
            crmPushEnviar($pdo, $inscricoes, [
                'titulo' => 'Retornar para ' . $oportunidade['nome'],
                'corpo' => ($oportunidade['retorno_nota'] ?: crmFunilDescricao($oportunidade))
                    . ($oportunidade['retorno_em'] < $hoje ? ' (atrasado desde ' . crmDataCurta((string) $oportunidade['retorno_em']) . ')' : ''),
                'url' => 'crm-funil.php?editar=' . (int) $oportunidade['id'],
                'tag' => 'crm-funil-' . (int) $oportunidade['id'],
                'tipo' => 'transferencia',
            ]);
        } catch (Throwable $e) {
            Logger::error('CRM funil: falha no aviso de retorno', ['action' => 'crm_funil_aviso_erro', 'erro' => $e->getMessage()]);
        }
    }

    return $total;
}
