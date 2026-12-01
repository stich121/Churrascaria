<?php
// Limpeza de clientes duplicados e nomes que são telefones (clientes-duplicados.php).
// - Agrupa clientes com o mesmo telefone normalizado (DDD + 8 últimos dígitos: pega diferenças de
//   pontuação, código 55 e nono dígito) para mesclar mantendo todos os vínculos (conversas do CRM,
//   orçamentos do funil, envios e reservas).
// - Encontra clientes cujo nome é um número de telefone (ex.: "31 994504084") e sugere o nome real
//   a partir das conversas do CRM ou das reservas com o mesmo telefone.

/** O texto do nome é só um número de telefone (ex.: "31 994504084", "(31) 99999-9999")? */
function crmNomePareceTelefone(string $nome): bool
{
    $limpo = trim($nome);
    if ($limpo === '') {
        return true;
    }
    // Sem letras, com 8 ou mais dígitos (ou apenas dígitos, espaços, parênteses, +, - e .).
    $digitos = crmSoDigitos($limpo);
    if (strlen($digitos) >= 8 && preg_match('/^[\d\s()+\-.,\/]+$/', $limpo)) {
        return true;
    }

    return false;
}

/** Chaves de telefone marcadas como "não são a mesma pessoa". */
function crmDuplicadosIgnorados(PDO $pdo): array
{
    $lista = json_decode(crmAjuste($pdo, 'duplicados_ignorados'), true);

    return is_array($lista) ? array_values(array_unique(array_filter($lista, 'is_string'))) : [];
}

/** Marca ou desmarca uma chave de telefone como ignorada na lista de duplicados. */
function crmDuplicadosMarcarIgnorado(PDO $pdo, string $chave, bool $ignorar): void
{
    $chave = preg_replace('/\D+/', '', $chave) ?? '';
    if ($chave === '') {
        return;
    }
    $lista = crmDuplicadosIgnorados($pdo);
    if ($ignorar) {
        if (!in_array($chave, $lista, true)) {
            $lista[] = $chave;
        }
    } else {
        $lista = array_values(array_filter($lista, fn ($item) => $item !== $chave));
    }
    crmSalvarAjustes($pdo, ['duplicados_ignorados' => json_encode($lista)]);
}

/**
 * Grupos de clientes com o mesmo telefone (DDD + 8 últimos dígitos), com contagem de reservas,
 * conversas do CRM e sugestão de qual registro manter como principal.
 */
function crmClientesDuplicados(PDO $pdo, bool $incluirIgnorados = false): array
{
    $clientes = $pdo->query('SELECT * FROM clientes ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
    $ignorados = array_flip(crmDuplicadosIgnorados($pdo));

    $porChave = [];
    foreach ($clientes as $cliente) {
        $chave = crmChaveTelefone((string) $cliente['telefone']);
        if ($chave === null) {
            continue;
        }
        $porChave[$chave][] = $cliente;
    }

    $grupos = [];
    foreach ($porChave as $chave => $itens) {
        if (count($itens) < 2) {
            continue;
        }
        $ignorado = isset($ignorados[$chave]);
        if ($ignorado && !$incluirIgnorados) {
            continue;
        }
        $grupos[$chave] = $itens;
    }
    if ($grupos === []) {
        return [];
    }

    // Contagens de uso no CRM (conversas e oportunidades) e nas reservas por telefone exato.
    $conversasPorCliente = [];
    try {
        foreach ($pdo->query('SELECT cliente_id, COUNT(*) FROM crm_conversas WHERE cliente_id IS NOT NULL GROUP BY cliente_id')->fetchAll(PDO::FETCH_NUM) as [$cid, $total]) {
            $conversasPorCliente[(int) $cid] = (int) $total;
        }
    } catch (PDOException $e) {
    }

    $oportunidadesPorCliente = [];
    try {
        foreach ($pdo->query('SELECT cliente_id, COUNT(*) FROM crm_oportunidades WHERE cliente_id IS NOT NULL GROUP BY cliente_id')->fetchAll(PDO::FETCH_NUM) as [$cid, $total]) {
            $oportunidadesPorCliente[(int) $cid] = (int) $total;
        }
    } catch (PDOException $e) {
    }

    $reservasPorTelefone = [];
    try {
        foreach ($pdo->query('SELECT telefone, COUNT(*) FROM reservas GROUP BY telefone')->fetchAll(PDO::FETCH_NUM) as [$tel, $total]) {
            $reservasPorTelefone[(string) $tel] = (int) $total;
        }
    } catch (PDOException $e) {
    }

    $resultado = [];
    foreach ($grupos as $chave => $itens) {
        $melhorId = (int) $itens[0]['id'];
        $melhorPontos = -1;
        $melhorNascimento = null;
        $melhorNome = '';
        $melhorTelefone = '';

        foreach ($itens as &$item) {
            $cid = (int) $item['id'];
            $item['conversas'] = $conversasPorCliente[$cid] ?? 0;
            $item['oportunidades'] = $oportunidadesPorCliente[$cid] ?? 0;
            $item['reservas'] = $reservasPorTelefone[(string) $item['telefone']] ?? 0;
            $item['nome_eh_telefone'] = crmNomePareceTelefone((string) $item['nome']);

            // Pontuação para sugerir o principal: nome de verdade > data de nascimento > mais uso.
            $pontos = (!$item['nome_eh_telefone'] ? 100 : 0)
                + (!empty($item['data_nascimento']) ? 50 : 0)
                + $item['conversas'] * 10
                + $item['reservas'] * 2
                + (mb_strlen(trim((string) $item['nome'])) > 8 ? 5 : 0);

            if ($pontos > $melhorPontos) {
                $melhorPontos = $pontos;
                $melhorId = $cid;
            }
            if ($melhorNascimento === null && !empty($item['data_nascimento'])) {
                $melhorNascimento = (string) $item['data_nascimento'];
            }
            if (!$item['nome_eh_telefone'] && mb_strlen(trim((string) $item['nome'])) > mb_strlen($melhorNome)) {
                $melhorNome = trim((string) $item['nome']);
            }
            $digitos = crmSoDigitos((string) $item['telefone']);
            if ($melhorTelefone === '' || strlen($digitos) > strlen(crmSoDigitos($melhorTelefone))) {
                $melhorTelefone = (string) $item['telefone'];
            }
        }
        unset($item);

        $melhorTelefoneFormatado = crmTelefoneExibicao(strlen(crmSoDigitos($melhorTelefone)) <= 11 ? '55' . crmSoDigitos($melhorTelefone) : crmSoDigitos($melhorTelefone));

        $resultado[] = [
            'chave' => $chave,
            'ignorado' => isset($ignorados[$chave]),
            'itens' => $itens,
            'sugestao_id' => $melhorId,
            'sugestao_nome' => $melhorNome !== '' ? $melhorNome : (string) $itens[0]['nome'],
            'sugestao_telefone' => $melhorTelefoneFormatado !== '' ? $melhorTelefoneFormatado : $melhorTelefone,
            'sugestao_nascimento' => $melhorNascimento,
        ];
    }

    return $resultado;
}

/**
 * Clientes cujo nome parece um número de telefone, com sugestão de nome real achada nas conversas do CRM
 * ou em reservas com o mesmo telefone.
 */
function crmClientesNomeTelefone(PDO $pdo): array
{
    $clientes = $pdo->query('SELECT * FROM clientes ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
    $problemas = array_values(array_filter($clientes, fn ($c) => crmNomePareceTelefone((string) $c['nome'])));
    if ($problemas === []) {
        return [];
    }

    // Mapa de nomes reais já conhecidos em crm_conversas e reservas (por chave de telefone).
    $nomesPorChave = [];
    try {
        foreach ($pdo->query("SELECT contato_externo, nome_contato FROM crm_conversas WHERE canal = 'whatsapp' AND nome_contato <> ''")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (!crmNomePareceTelefone((string) $c['nome_contato'])) {
                $chave = crmChaveTelefone((string) $c['contato_externo']);
                if ($chave !== null && !isset($nomesPorChave[$chave])) {
                    $nomesPorChave[$chave] = trim((string) $c['nome_contato']);
                }
            }
        }
    } catch (PDOException $e) {
    }
    try {
        foreach ($pdo->query("SELECT telefone, nome_cliente FROM reservas WHERE nome_cliente <> '' ORDER BY id DESC LIMIT 2000")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!crmNomePareceTelefone((string) $r['nome_cliente'])) {
                $chave = crmChaveTelefone((string) $r['telefone']);
                if ($chave !== null && !isset($nomesPorChave[$chave])) {
                    $nomesPorChave[$chave] = trim((string) $r['nome_cliente']);
                }
            }
        }
    } catch (PDOException $e) {
    }

    foreach ($problemas as &$cliente) {
        $chave = crmChaveTelefone((string) $cliente['telefone']);
        $cliente['sugestao_nome'] = $chave !== null ? ($nomesPorChave[$chave] ?? '') : '';
    }
    unset($cliente);

    return $problemas;
}

/**
 * Mescla $removerIds dentro do cliente $manterId dentro de uma transação:
 * atualiza dados do principal, transfere conversas, oportunidades, envios e padroniza telefones das reservas.
 */
function crmJuntarClientes(PDO $pdo, int $manterId, array $removerIds, array $dados, array $autor): array
{
    $falha = fn (string $erro) => ['ok' => false, 'erro' => $erro];

    $removerIds = array_values(array_unique(array_filter(array_map('intval', $removerIds), fn ($id) => $id > 0 && $id !== $manterId)));
    if ($manterId < 1 || $removerIds === []) {
        return $falha('Escolha o cliente principal e pelo menos um duplicado para juntar.');
    }

    $principal = crmBuscarCliente($pdo, $manterId);
    if ($principal === null) {
        return $falha('Cliente principal não encontrado.');
    }

    $nome = trim(mb_substr(crmLimparTexto((string) ($dados['nome'] ?? $principal['nome']), 200), 0, 100));
    $telefone = trim(mb_substr((string) ($dados['telefone'] ?? $principal['telefone']), 0, 20));
    $churrascaria = in_array($dados['churrascaria'] ?? '', CRM_CASAS, true) ? $dados['churrascaria'] : ($principal['churrascaria'] ?: CRM_CHURRASCARIA_PADRAO);
    $nascimento = trim((string) ($dados['data_nascimento'] ?? ''));
    if ($nascimento !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $nascimento, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
        return $falha('Data de nascimento inválida.');
    }
    $nascimento = $nascimento !== '' ? $nascimento : null;

    if ($nome === '' || crmChaveTelefone($telefone) === null) {
        return $falha('Informe um nome e um telefone válido com DDD.');
    }

    // Confere se o telefone escolhido não colide com um cliente fora deste grupo.
    $todosIds = array_merge([$manterId], $removerIds);
    $marcadoresTodos = implode(',', array_fill(0, count($todosIds), '?'));
    $colisao = $pdo->prepare("SELECT id, nome FROM clientes WHERE telefone = ? AND id NOT IN ($marcadoresTodos)");
    $colisao->execute(array_merge([$telefone], $todosIds));
    if ($outro = $colisao->fetch(PDO::FETCH_ASSOC)) {
        return $falha('O telefone "' . $telefone . '" já pertence a outro cliente (' . $outro['nome'] . ').');
    }

    $marcadoresRemover = implode(',', array_fill(0, count($removerIds), '?'));
    $stmtRemovidos = $pdo->prepare("SELECT * FROM clientes WHERE id IN ($marcadoresRemover)");
    $stmtRemovidos->execute($removerIds);
    $removidos = $stmtRemovidos->fetchAll(PDO::FETCH_ASSOC);
    if ($removidos === []) {
        return $falha('Os clientes duplicados já foram removidos.');
    }

    // Aproveita a data de nascimento de algum duplicado se o principal estiver sem.
    if ($nascimento === null) {
        foreach ($removidos as $rem) {
            if (!empty($rem['data_nascimento'])) {
                $nascimento = (string) $rem['data_nascimento'];
                break;
            }
        }
    }

    $pdo->beginTransaction();
    try {
        // Transfere vínculos no CRM antes de apagar os duplicados.
        foreach (['crm_conversas', 'crm_oportunidades', 'crm_envios'] as $tabela) {
            try {
                $pdo->prepare("UPDATE {$tabela} SET cliente_id = ? WHERE cliente_id IN ($marcadoresRemover)")
                    ->execute(array_merge([$manterId], $removerIds));
            } catch (PDOException $e) {
            }
        }

        // Padroniza o telefone das reservas dos duplicados para o telefone mantido.
        $telefonesAntigos = array_values(array_unique(array_filter(array_map(fn ($r) => (string) $r['telefone'], $removidos))));
        if ($telefonesAntigos !== []) {
            $marcadoresTel = implode(',', array_fill(0, count($telefonesAntigos), '?'));
            $pdo->prepare("UPDATE reservas SET telefone = ? WHERE telefone IN ($marcadoresTel)")
                ->execute(array_merge([$telefone], $telefonesAntigos));
        }

        // Apaga os duplicados antes de atualizar o telefone (evita erro de índice único se o telefone era de um removido).
        $pdo->prepare("DELETE FROM clientes WHERE id IN ($marcadoresRemover)")->execute($removerIds);

        $pdo->prepare('UPDATE clientes SET nome = ?, telefone = ?, churrascaria = ?, data_nascimento = ? WHERE id = ?')
            ->execute([$nome, $telefone, $churrascaria, $nascimento, $manterId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Logger::error('Falha ao juntar clientes duplicados', ['action' => 'crm_juntar_clientes_erro', 'exception' => $e]);

        return $falha('Não foi possível juntar os clientes. Tente novamente.');
    }

    $depois = historicoBuscarRegistro($pdo, 'cliente', $manterId);
    registrarHistorico($pdo, 'cliente', $manterId, 'editou', historicoDescrever('cliente', $depois) . ' (juntou ' . count($removidos) . ' duplicado(s))', $principal, $depois, [], $autor);
    foreach ($removidos as $rem) {
        registrarHistorico($pdo, 'cliente', (int) $rem['id'], 'excluiu', historicoDescrever('cliente', $rem) . ' (mesclado em #' . $manterId . ')', $rem, null, [], $autor);
    }
    crmMapaClientesPorChave($pdo, true);
    Logger::audit('clientes_mesclados', ['principal_id' => $manterId, 'removidos' => $removerIds]);

    return ['ok' => true, 'erro' => null, 'removidos' => count($removidos)];
}

/** Corrige o nome de um cliente que estava cadastrado com telefone no lugar do nome. */
function crmCorrigirNomeCliente(PDO $pdo, int $clienteId, string $novoNome, array $autor): array
{
    $novoNome = trim(mb_substr(crmLimparTexto($novoNome, 200), 0, 100));
    if ($novoNome === '' || crmNomePareceTelefone($novoNome)) {
        return ['ok' => false, 'erro' => 'Informe um nome real para o cliente.'];
    }
    $antes = crmBuscarCliente($pdo, $clienteId);
    if ($antes === null) {
        return ['ok' => false, 'erro' => 'Cliente não encontrado.'];
    }

    $pdo->prepare('UPDATE clientes SET nome = ? WHERE id = ?')->execute([$novoNome, $clienteId]);
    $depois = historicoBuscarRegistro($pdo, 'cliente', $clienteId);
    registrarHistorico($pdo, 'cliente', $clienteId, 'editou', historicoDescrever('cliente', $depois) . ' (corrigiu nome que era telefone)', $antes, $depois, [], $autor);
    crmMapaClientesPorChave($pdo, true);
    Logger::audit('cliente_nome_corrigido', ['cliente_id' => $clienteId]);

    return ['ok' => true, 'erro' => null];
}
