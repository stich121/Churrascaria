# 🔥 Churrascaria Pampulha - Novo Site

Site moderno, responsivo e interativo da Churrascaria Pampulha.

## ✨ Características

- **Design Responsivo**: Funciona perfeitamente em desktop, tablet e mobile
- **Logo Grande**: Logo da churrascaria bem dimensionada na navbar
- **Botão WhatsApp Flutuante**: Contacte direto pelo WhatsApp com um clique
- **Seções Completas**: Início, Cardápio, Rodízios, Eventos, Quem Somos, Contato
- **Animações Suaves**: Efeitos visuais modernos e agradáveis
- **Formulário de Contato**: Para que clientes entrem em contato diretamente

## 📁 Arquivos

- `index.html` - Estrutura HTML da página
- `style.css` - Estilos CSS modernos e responsivos
- `script.js` - Interatividade e animações
- `Logo Branca carroça MC.png` - Logo da churrascaria
- `whatsapp-icon.png` - Ícone do WhatsApp

## 📱 Contato

- **Telefone**: (31) 3582-5158
- **WhatsApp**: +55 31 84449047
- **Email**: contato@churrascariapampulha.com.br
- **Endereço**: Av. Pedro I, 568 - Itapoã, Belo Horizonte - MG

## 🚀 Como Usar

1. Abra `index.html` no navegador
2. Ou faça upload para um servidor web
3. O site é totalmente responsivo e funciona em qualquer dispositivo

## 🔐 Área do Funcionário

Acesso restrito à equipe (link "Área Funcionário" no rodapé), com banco MySQL via PHP/PDO e 3 níveis de permissão:

- **Nível 1 - Atendente**: cadastra e visualiza reservas (cliente, telefone, churrascaria, data do pedido, data/hora/qtde
  de pessoas da reserva, valor, status, confirmação, observação), atualiza confirmação/comparecimento,
  cadastra mesas do espaço.
- **Nível 2 - Gerente**: tudo do atendente + exclui reservas/mesas + cadastra/gerencia atendentes.
- **Nível 3 - Nível Superior**: acesso total, incluindo cadastro de gerentes e outros níveis superiores.

Na tela "Mesas" (acessível pelo menu, ao lado de "Funcionários") é possível cadastrar a quantidade de mesas
do espaço, escolhendo entre 2, 4 ou 6 lugares por mesa — a tela mostra o total de mesas e de lugares disponíveis.

Arquivos: `area-reservas.php` (login), `painel-reservas.php` (reservas), `mesas.php` (mesas do espaço),
`funcionarios.php` (gestão de equipe, nível ≥ 2), `trocar-senha.php`, `logout.php`, `auth.php`/`config.php`
(sessão e conexão com o banco) e `schema.sql` (estrutura das tabelas).

### Deploy no Hostinger

1. No phpMyAdmin do banco (ex.: `u654041352_Reserva`), importe `schema.sql` na aba "Importar" ou "SQL".
   Isso já cria o admin inicial (usuário `Matheus.dias`, nível 3) — troque a senha pela tela "Trocar senha"
   depois do primeiro login.
2. Edite `config.php` com o host/usuário/senha reais do banco (hPanel > Bancos de Dados > Gerenciar).
3. **Importante:** suba o `config.php` (com as credenciais reais) **uma pasta acima da `public_html`**,
   não dentro dela. No Gerenciador de Arquivos do hPanel, navegue até a pasta do domínio (que contém a
   `public_html`), e coloque o `config.php` ali, ao lado da pasta `public_html` — não dentro. Assim, mesmo
   apagando/substituindo tudo dentro da `public_html` num deploy futuro, o `config.php` não é afetado e o
   site não cai com erro 500 por falta dele.
4. Suba todos os outros arquivos `.php`, `.html`, `.css`, `.js` e as imagens para dentro da `public_html`.
5. Faça login em `area-reservas.php` com o usuário admin e cadastre os demais funcionários pela tela
   "Funcionários".
6. Para criar outro admin manualmente no futuro, gere o hash da senha localmente com PHP
   (`php -r "echo password_hash('SENHA_AQUI', PASSWORD_DEFAULT);"`) e insira no banco via phpMyAdmin —
   não suba scripts utilitários de geração de hash para o servidor de produção.
7. Se o site já estava no ar antes da tabela `mesas` existir, não reimporte `schema.sql` inteiro (o INSERT
   do admin vai falhar por duplicidade). Em vez disso, rode só o trecho `CREATE TABLE IF NOT EXISTS mesas (...)`
   de `schema.sql` na aba "SQL" do phpMyAdmin.
8. Se o site já estava no ar antes dos campos novos da reserva (churrascaria, data do pedido, valor, status,
   confirmação, pessoas que compareceram, observação), rode este `ALTER TABLE` na aba "SQL" do phpMyAdmin pra atualizar a
   tabela `reservas` existente sem perder os dados:
   ```sql
   ALTER TABLE reservas
       ADD COLUMN churrascaria VARCHAR(60) NOT NULL DEFAULT 'Churrascaria Pampulha' AFTER telefone,
       ADD COLUMN data_pedido DATE NULL AFTER churrascaria,
       ADD COLUMN pessoas_compareceram SMALLINT UNSIGNED NULL AFTER pessoas,
       ADD COLUMN valor DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER pessoas_compareceram,
       ADD COLUMN status_reserva VARCHAR(20) NOT NULL DEFAULT 'Reservado' AFTER valor,
       ADD COLUMN confirmacao VARCHAR(20) NOT NULL DEFAULT 'Pendente' AFTER status_reserva,
       ADD COLUMN observacao VARCHAR(255) NULL AFTER confirmacao;
   ```
9. Se a sua tabela já tem os campos antigos e falta apenas a churrascaria, rode só:
   ```sql
   ALTER TABLE reservas
       ADD COLUMN churrascaria VARCHAR(60) NOT NULL DEFAULT 'Churrascaria Pampulha' AFTER telefone;
   ```

## 🥩 Sobre

A Churrascaria Pampulha oferece uma opção de churrasco nobre com ambiente familiar e atendimento especial.

---

Desenvolvido com ❤️ para a Churrascaria Pampulha

## Feito no codex

- Atualização automática do dashboard a cada 30 segundos, sem recarregar a página inteira.
- Controle de sessão por inatividade: se o usuário ficar mais de 1 hora sem mexer no site, o login é desconectado.
- Criação do arquivo `atividade.php` para registrar atividade real do usuário no servidor.
- Criação do arquivo `sessao.js` para monitorar interações no navegador e redirecionar para logout quando a sessão expirar.
- Ajuste no refresh automático do dashboard para não renovar a sessão sozinho.
- Inclusão do controle de sessão nas páginas internas da área de funcionário.
- Mensagem na tela de login quando a sessão for encerrada por inatividade.

## Feito no Claude

- Backend PHP/MySQL completo da Área do Funcionário, com 3 níveis de acesso (atendente, gerente, nível superior).
- Tela de login (`area-reservas.php`), painel de reservas (`painel-reservas.php`), gestão de equipe (`funcionarios.php`),
  troca de senha (`trocar-senha.php`) e logout, além de `auth.php`/`config.php` (sessão e conexão com o banco) e
  `schema.sql` (estrutura das tabelas).
- Cadastro de admin inicial (`Matheus.dias`, nível 3) no `schema.sql`.
- Campos completos na reserva: cliente, telefone, churrascaria, data do pedido, data/hora/quantidade de pessoas,
  pessoas que compareceram, valor, status, confirmação e observação — com máscaras de telefone e valor.
- Seletor de churrascaria nas reservas e no filtro do dashboard.
- Botão de edição das reservas no painel.
- Cadastro de mesas do espaço (2, 4 ou 6 lugares), movido para página própria (`mesas.php`) ao lado de Funcionários,
  com totais de mesas e lugares disponíveis.
- Dashboard inicial pós-login com resumo do dia, seletor de data e visões diária, semanal e mensal (em abas).
- Redesenho visual das páginas internas (login, painel, mesas, funcionários).
- Bloqueio anti-bruteforce no login da área de reservas.
- Botão de mostrar/ocultar senha no login e na troca de senha, com ajuste de posição no campo.
- Organização do `config.php` fora da `public_html` por segurança, com `config.example.php` como modelo.
- Cache-busting (`?v=`) no `style.css` para evitar cache desatualizado após deploys.
- Ajustes visuais do site público: remoção de gradiente escuro dos cards do cardápio, atualização do mapa de
  contato (Leaflet/Google Maps), simplificação da seção de contato e remoção de seções (Promoções, Happy Hour,
  Vouchers).
- Remoção de todas as referências à data de fundação/tempo de casa na landing page (`index.html`), a pedido do
  cliente: meta description ("desde 1982"), selo do topo ("Tradição desde 1982" → "Churrascaria · Belo Horizonte"),
  subtítulo do topo ("há mais de 40 anos"), seção Quem Somos (selo "Nossa História" → "Quem Somos", título
  "Desde 1982 em Belo Horizonte" → "Churrasco nobre em Belo Horizonte", parágrafo "Por mais de 40 anos"), card
  "+40 Anos de tradição" (removido; ficou só "+20 Cortes no rodízio") e rodapé ("A melhor churrascaria desde 1982"
  → "A melhor churrascaria de BH"). A seção "Desde 1982" deste README virou "Sobre". O ano automático do
  copyright no rodapé foi mantido, pois não se refere à fundação.
- Aniversariantes do mês como pop-up no celular (`dashboard.php` + `style.css`): em telas de até 900px a lista de
  aniversariantes não aparece mais empilhada acima do dashboard. No lugar, há um botão **"Aniversariantes (N)"**
  (N = quantidade do mês; vermelho, ou verde `#1b5e20` com o Casarão Itaú selecionado) logo abaixo do cabeçalho
  "Dashboard". Ao tocar, a lista abre centralizada sobre um fundo escurecido, com rolagem própria e a página de trás
  travada. Fecha pelo botão ✕ no cabeçalho do pop-up, tocando no fundo ou com Esc, e também se a tela passar de
  900px (ex.: celular girado). No computador nada mudou (barra lateral como antes; botão, ✕ e fundo ficam ocultos).
  O controle é a classe `aniversariantes-aberto` no `<body>`, ligada pela função `inicializarPopupAniversariantes()`
  com delegação de eventos no `document`, porque a atualização automática de 30s substitui a seção `.painel-reservas`
  inteira. Versão do CSS no dashboard atualizada para `style.css?v=20261127-1`.
- Menu único da área do funcionário (`menu-funcionario.php`): o `<nav>` estava copiado em 8 páginas e as cópias
  já divergiam (em `logs.php` faltavam Mesas, Tipos de Reserva e Clientes e "Funcionários" aparecia sem checar o
  nível; o dashboard não tinha link para si mesmo). Agora `dashboard.php`, `painel-reservas.php`, `mesas.php`,
  `tipos-reserva.php`, `clientes.php`, `funcionarios.php`, `logs.php` e `trocar-senha.php` fazem
  `include __DIR__ . '/menu-funcionario.php'`. A lista de itens fica num só lugar: Dashboard, Painel de Reservas,
  Mesas, Tipos de Reserva, Clientes, Funcionários (gerente ou acima), Logs (só desenvolvedor autorizado), Trocar
  senha e Sair. Aberto direto pelo navegador, o arquivo responde 404.
- Página atual destacada no menu: o item da tela aberta recebe `class="is-atual"` e `aria-current="page"`
  (sublinhado dourado no computador; faixa dourada à esquerda e fundo mais claro no menu do celular).
- A logo da área do funcionário leva ao **Dashboard** (antes abria o site público `index.html`) e mostra a logo da
  churrascaria escolhida.
- Churrascaria escolhida guardada na sessão (`$_SESSION['churrascaria_selecionada']`), com funções novas em
  `auth.php`: `opcoesChurrascariaNavegacao()` (Pampulha, Casarão Itaú e, para nível superior, Todos),
  `churrascariaSelecionada()` (um `?churrascaria=` válido troca e grava; sem ele, vale a sessão; padrão Pampulha),
  `nomeChurrascariaSelecionada()`, `temaCasaraoAtivo()` e `urlTrocarChurrascaria()`. A atualização automática de 30s
  do dashboard não grava na sessão, para uma aba antiga não desfazer a troca feita em outra.
  - Seletor fixo **"Pampulha | Casarão Itaú"** (+ "Todos" para nível superior) no menu de todas as páginas, também
    visível no celular ao lado do botão de menu. Ele recarrega a mesma página mantendo os outros filtros do endereço.
  - Cor: com Casarão Itaú escolhido, menu (inclusive o menu aberto do celular) e cabeçalho das páginas ficam verdes
    em todas as telas, não só no dashboard.
  - Filtro inicial: dashboard e `imprimir-reservas.php` abrem na churrascaria escolhida; `clientes.php` abre filtrado
    por ela (a aba "Todos" de clientes continua para todos os níveis, mas só fica gravada na sessão para nível
    superior); os formulários de nova reserva, nova mesa e novo cliente já vêm com ela selecionada. A lista do Painel
    de Reservas e a de Mesas continuam mostrando as duas casas (não tinham filtro de churrascaria).
- CSS novo no fim do `style.css` (classes `.navbar-funcionario`, `.menu-unidade`, `.menu-unidade-opcao`,
  `.is-atual`), com os itens do menu sem quebrar linha no computador. Versão do CSS em todas as páginas internas:
  `style.css?v=20261127-2`.
- Menu agrupado (`menu-funcionario.php`): à vista ficam só **Dashboard**, **Reservas** (o Painel de Reservas),
  **Clientes** e o botão **"+ Nova reserva"**. Mesas, Tipos de Reserva, Funcionários (gerente ou acima) e Logs (só
  desenvolvedor) foram para o grupo **"Configurações"**; "Trocar senha" e "Sair" foram para o grupo com o **primeiro
  nome do usuário**. No computador os grupos abrem como lista suspensa; no celular, dentro do menu de três tracinhos,
  abrem como sanfona. O grupo que contém a página aberta fica destacado. O abre/fecha está em `pwa-head.php`
  (`inicializarGruposMenu()`, delegação no `document`): fecha ao clicar fora, com Esc ou ao abrir o outro grupo.
- Botão **"+ Nova reserva"** sempre à mão: no menu do computador (vermelho, ou verde no Casarão) e, no celular
  (até 768px), como botão redondo flutuante no canto inferior direito (`.fab-nova-reserva`, some quando o pop-up de
  aniversariantes está aberto e na impressão). Ele leva a `painel-reservas.php#nova-reserva`: a página rola até o
  formulário e o cursor vai para o nome do cliente. Na própria tela de reservas, só rola até o formulário, sem
  perder os filtros. No dashboard, o botão leva junto a data que está na tela (`$dataNovaReserva`), e o campo
  "Data da reserva" já vem preenchido com ela.
- Dashboard → Painel de Reservas levando a data e a churrascaria: o botão "Ver Painel de Reservas" abre
  `painel-reservas.php?data=<dia da tela>&churrascaria=<casa da tela>`.
- Filtros novos no Painel de Reservas (barra acima dos números):
  - **Dia** (`?data=AAAA-MM-DD`): sem ele, a lista mostra todas as datas, como antes. O link "Todas as datas" tira o
    filtro.
  - **Casa**: a lista e os números (total, confirmadas, pendentes, pessoas) agora seguem a churrascaria escolhida no
    menu. Com "Todos" (nível superior) aparecem as duas. Para qualquer nível há o link **"Ver as duas casas"**
    (`?casas=ambas`) e, de volta, "Só <casa>".
  - A pesquisa por nome/telefone continua procurando em **todas** as reservas, sem o filtro de dia e casa.
  - Depois de criar, editar, salvar comparecimento ou excluir, a lista volta com os mesmos filtros, a mesma página e a
    mesma ordenação: os formulários enviam `filtro_data` e `filtro_casas`, e `urlPainelReservas()` os coloca de
    volta no endereço. As funções novas são `filtrosPainelReservas()`, `casaFiltroPainelReservas()`,
    `camposFiltroPainelReservas()` e `urlFiltroPainelReservas()`.
  - "Imprimir reservas do dia" no painel imprime o dia filtrado, quando há um.
- Setas **"◀ Hoje ▶"** na data do dashboard e do painel: avançam e voltam um dia, mantendo aba, churrascaria e
  ordenação. "Hoje" fica preenchido quando a data mostrada já é hoje. Substituiu o link "Voltar para hoje" do
  dashboard. Ao trocar Dia/Semana/Mês, as setas passam a levar a aba escolhida.
- Correção no celular (até 900px): a coluna principal do dashboard se alargava até a largura da tabela de reservas e
  a página "vazava" para o lado (barra de data, abas e botões passavam da tela). Agora `.painel-conteudo-principal`
  ocupa só a largura da tela, e a tabela rola dentro do próprio quadro.
- Versão do CSS em todas as páginas internas: `style.css?v=20261127-3`.
- Teste feito localmente com MariaDB temporário (XAMPP) e reservas de exemplo, como nível superior e como atendente,
  em 1280px e 390px: menu e grupos, botão flutuante, setas, filtros do painel, filtros mantidos depois de salvar e
  pesquisa. Não houve erros de JavaScript.
- **Histórico de alterações** (`historico.php`, menu **Configurações → Histórico de alterações**, gerente ou acima):
  mostra quem alterou, quando, o quê e o valor de **antes** e de **depois** de cada campo.
  - O que entra: criar, editar e excluir **reservas** (inclusive confirmar e marcar comparecimento, no painel e no
    dashboard), **clientes** (inclusive os criados ou atualizados sozinhos a partir de uma reserva, marcados
    "(pela reserva)"), **mesas**, **tipos de reserva** e **funcionários** (nome, usuário, nível, ativo/inativo).
    Troca de senha aparece só como "Senha: alterada", nunca com o valor.
  - Cada item mostra a ação (Criou em verde, Editou em azul, Excluiu em vermelho), o tipo, a descrição (ex.: cliente
    + data e hora da reserva), a churrascaria, quem fez e a data/hora. Na edição, só os campos que mudaram, com o
    antes riscado e o depois em verde. Na criação, os valores preenchidos. Na exclusão, como o registro estava,
    para dar para refazer se foi engano. Salvar um formulário sem mudar nada não gera registro.
  - Filtros: período (de/até), quem, o quê (reserva, cliente...), ação e busca livre (nome, telefone, valor...).
    O link **"Histórico deste registro"** mostra tudo o que aconteceu com aquela reserva/cliente/etc.
    30 itens por página, do mais novo para o mais antigo.
  - Banco: tabela nova `historico_alteracoes` (também no `schema.sql`). O sistema cria a tabela sozinho na primeira
    vez, então não precisa rodar SQL no phpMyAdmin. Guarda o nome de quem alterou no momento, para o histórico
    continuar legível mesmo se o funcionário for excluído. Os campos mudados ficam em JSON na coluna `alteracoes`.
  - Código: `lib/Historico.php` (incluído pelo `auth.php`) com `registrarHistorico()`, `historicoBuscarRegistro()`
    (lê o "antes"), `historicoDiferencas()`, `historicoDescrever()` e `garantirTabelaHistorico()`. Se gravar o
    histórico falhar, a ação do usuário continua normalmente e o erro vai para `logs/error.log`.
  - Horário gravado em horário de Brasília (`America/Sao_Paulo`), independente do fuso do servidor.
  - A tela "Logs" (só desenvolvedor) continua existindo: é o log técnico (`logs/*.log`); o histórico é a versão para
    a equipe.
  - Correções junto: ao criar reserva, o `reserva_id` do log de auditoria podia sair com o id do cliente (o
    `lastInsertId()` era lido depois de salvar o cliente); e o painel de reservas dava erro se o POST viesse sem
    `ordenacao`.
  - Testado com MariaDB temporário: criar/editar/confirmar/comparecimento/excluir reserva, cliente automático e
    manual, mesa, tipo de reserva, funcionário (com troca de senha e ativar/desativar); filtros, histórico de um
    registro, 1280px e 390px sem vazar a tela; atendente recebe 403 e não vê o item no menu.


## 📲 App do CRM separado do site (01/12/2026)

O CRM saiu do site e virou um **app à parte**, na pasta **`crm-app/`**. Ele usa o **mesmo banco** e o **mesmo
`config.php`** do site, mas é publicado em outro endereço (sugestão: `crm.SEU-DOMINIO`). Tem login, sessão, menu,
ícone, service worker e versão próprios, e pode ser **instalado** no computador e no celular como um aplicativo.

> As seções de CRM mais abaixo foram escritas antes da separação. Onde elas citam `crm.php`, `crm-envios.php`,
> `lib/Crm*.php`, `lib/MetaApi.php`, `webhook-meta.php`, `crm-cron.php`, `clientes-duplicados.php` ou `ferramentas/`,
> leia `crm-app/...`. O funcionamento das telas não mudou.

### Por que um app instalável (PWA) e não um programa .exe/.apk
- O CRM é feito em PHP no servidor: qualquer "app" precisaria abrir essas mesmas telas. Um PWA faz isso sem
  loja e sem instalador, e **atualiza sozinho** a cada publicação.
- Os avisos com o app fechado (Web Push) já funcionam em PWA. Num .exe (Electron) eles não funcionam do mesmo jeito.
- Instala no Windows/Mac (Chrome ou Edge), no Android (Chrome) e no iPhone (Safari → Adicionar à Tela de Início).
- Se um dia precisar de `.apk` para a Play Store, dá para empacotar este mesmo PWA (TWA/PWABuilder) sem reescrever nada.

### O que fica onde
| | Site (`public_html`) | App do CRM (`crm-app/`) |
|---|---|---|
| Telas | Dashboard, Reservas, Clientes, Mesas, Funcionários, Logs... | Conversas, Funil, Envios, Relatórios, Ajustes do CRM, Limpar duplicados |
| Login | `area-reservas.php` | `index.php` (mesmos usuários e senhas, **sessão separada**: cookie `crm_app_sessao`) |
| Quem entra | todos os funcionários | por enquanto só o desenvolvedor (`crmPodeUsar()` em `crm-app/auth.php`); quem não tem acesso vê um aviso no login |
| Menu | `menu-funcionario.php` (o item "CRM" abre o app em outra janela, com o número de conversas esperando) | `menu-crm.php` (logo, casa escolhida, "Reservas" abre o site, instalar app, usuário, versão, sair) |
| PWA | `manifest.json` "Reservas Pampulha", `service-worker.js` (sem a parte de avisos do CRM) | `manifest.json` "CRM Churrascaria" (ícone com balão verde e atalhos), `service-worker.js` com os avisos |
| Estilos | `style.css` (sem o CRM; ficaram só `.link-crm` e `.menu-contador`) | `style.css` próprio (base do site + todo o visual do CRM) e `crm-relatorios.css` |
| Logs | `logs/` | `crm-app/logs/` |
| Webhook da Meta e cron | — | `crm-app/webhook-meta.php` e `crm-app/crm-cron.php` |

- **Atalhos antigos:** o `crm.php` que ficou no site só redireciona para a mesma tela no app (mantém `?c=`, `?abrir_cliente=`...).
- **Ícone do WhatsApp** em Clientes, Reservas e Dashboard: abre a conversa no app, em outra janela. Se a pessoa não
  estiver logada no app, depois do login ela volta direto para a conversa pedida (`index.php?voltar=`, que só aceita telas do próprio app).
- **Arquivos copiados do site para o app** (se a regra mudar no site, traga a mudança para o app): `auth.php` (adaptado: nome da
  sessão, `crmPodeUsar()`, `crmDestinoSeguro()`, login e saída do app), `atividade.php`, `log-cliente.php`,
  `logger.js`, `sessao.js`, `lib/Logger.php`, `lib/Historico.php`, `offline.html`, logos e ícones.

### Como o app acha o banco (`crm-app/pasta-privada.php` e `crm-app/conexao.php`)
O app carrega o **mesmo `config.php`** do site, procurando nesta ordem:
1. a variável de ambiente `CRM_CONFIG` (caminho completo), se existir;
2. **duas pastas acima** do app: com o app em `public_html/crm/`, é o `config.php` ao lado da `public_html`, que o site já usa;
3. **uma pasta acima**: com o app numa pasta própria (ex.: `domains/crm.SEU-DOMINIO/public_html/`), é o `config.php` ao lado dela.

A pasta onde o `config.php` estiver é a "pasta privada": as cópias das mídias continuam em `crm-midia/` ali, fora da
parte pública e no mesmo lugar de antes, então as fotos e os áudios já guardados continuam aparecendo.

No `config.php` entram duas linhas novas, que já estão no `config.example.php`:
- `$SITE_URL`: endereço do site (ex.: `https://seudominio.com.br`). O app usa nos links "Reservas", "Abrir em Clientes",
  "Ver no painel" e "Trocar senha". Vazio = esses links não aparecem.
- `$CRM_APP_URL`: endereço do app (ex.: `https://crm.seudominio.com.br`). O site usa no item "CRM" do menu e no ícone
  do WhatsApp. Vazio = `crm/` (app publicado em `public_html/crm`).

### Versão do app (`crm-app/versao.php`)
- `CRM_APP_VERSAO` (hoje **1.0.0**) aparece no login e no menu do usuário e entra no endereço do `style.css` e do
  `service-worker.js`. **Suba a versão a cada publicação do app**: é ela que faz os aparelhos com o app instalado
  baixarem os arquivos novos.
- O `.htaccess` do app abre o `index.php` na raiz, esconde `lib/`, `logs/`, `ferramentas/` e os arquivos internos
  (`auth.php`, `conexao.php`...) e pede que o `service-worker.js` não fique em cache.

### Publicação feita em 01/12/2026 (como está no ar)
- **O site publica sozinho pelo GitHub:** a Hostinger está ligada ao repositório ("Implantação automática", filial `main`,
  diretório `public_html`). Cada push na `main` copia o repositório inteiro para a `public_html`, inclusive a pasta
  `crm-app/`, e apaga o que saiu do Git. Por isso os arquivos antigos do CRM já sumiram do site sozinhos (`crm-envios.php`,
  `lib/Crm.php` etc. dão 404) e **não é preciso enviar zip nem apagar nada à mão**.
- **Subdomínio:** `crm.churrascariapampulha.com.br`, criado em hPanel → Domínios → Subdomínios com **pasta personalizada
  `public_html/crm-app`**. Assim o app é a mesma pasta que o GitHub atualiza; não há cópia separada para manter.
  O SSL saiu na hora. O app também abre em `churrascariapampulha.com.br/crm-app/` (é a mesma pasta).
- **`config.php`** (fora da `public_html`, em `domains/churrascariapampulha.com.br/`): ganhou `$SITE_URL` (endereço do site)
  e `$CRM_APP_URL` (`https://crm.churrascariapampulha.com.br`). O app acha esse arquivo pelo candidato "duas pastas acima".
- **Conferido no ar:** site e `area-reservas.php` respondem 200; `crm.php` do site redireciona para o subdomínio; no
  subdomínio o login abre, `manifest.json` e `service-worker.js` respondem e `lib/`, `conexao.php` (404) e `webhook-meta.php`
  sem token (403) ficam fechados; o login com o usuário desenvolvedor entrou e Conversas e Relatórios abriram com os dados reais.
- **DNS:** logo depois de criado, o subdomínio já respondia no DNS do Google, mas o DNS do provedor de internet local ainda
  dizia "não existe" (cache). Isso se resolve sozinho em até algumas horas.
- **Falta (depende da Meta):** Cron Job e webhook apontando para `public_html/crm-app/` (`crm-cron.php` e
  `https://crm.churrascariapampulha.com.br/webhook-meta.php`), e religar o sino de avisos no app.

### Como publicar na Hostinger (manual, se a implantação automática for desligada)
1. No hPanel, vá em **Domínios → Subdomínios** e crie o `crm` (fica `crm.SEU-DOMINIO`). Anote a pasta que a Hostinger criar.
2. Pelo Gerenciador de Arquivos, envie **o conteúdo** da pasta `crm-app/` para essa pasta, incluindo o `.htaccess`, `lib/`,
   `icons/` e `logs/`. A pasta `ferramentas/` não precisa subir.
3. Confira se o `config.php` está onde o app procura (veja acima). Se a pasta do subdomínio for `public_html/crm`, não
   precisa mexer. Se for uma pasta própria, copie o `config.php` para o lado dela ou use a variável `CRM_CONFIG`.
4. No `config.php`, preencha `$SITE_URL` e `$CRM_APP_URL`.
5. No site, suba `auth.php`, `menu-funcionario.php`, `crm.php` (o redirecionador), `service-worker.js`, `style.css` e
   `config.example.php`, e também as páginas que mudaram só pela versão nova do CSS: `area-reservas.php`, `clientes.php`,
   `dashboard.php`, `funcionarios.php`, `historico.php`, `logs.php`, `mesas.php`, `painel-reservas.php`,
   `tipos-reserva.php` e `trocar-senha.php`.
6. **Apague do site** os arquivos do CRM que agora moram no app: `crm-*.php`, `crm*.js`, `crm-relatorios.css`,
   `clientes-duplicados.php`, `webhook-meta.php`, `lib/Crm*.php` e `lib/MetaApi.php`. O `crm.php` do site fica, porque é o redirecionador.
7. Quando ligar a Meta: o endereço do webhook passa a ser `https://crm.SEU-DOMINIO/webhook-meta.php` e o Cron Job passa
   a chamar o `crm-cron.php` na pasta nova. O caminho exato aparece em Ajustes do CRM → Automações.
8. Os avisos (sino) precisam ser ligados de novo no app, porque o endereço mudou.

**Pacotes prontos para enviar** (gerados do commit, sem `config.php` nem arquivos fora do Git). No Gerenciador de
Arquivos, envie o `.zip` para a pasta certa e use "Extrair":
- `git archive --format=zip -o app-crm.zip HEAD:crm-app -- . ':!ferramentas'` → conteúdo da pasta do subdomínio (passo 2).
- `git archive --format=zip -o site.zip HEAD auth.php menu-funcionario.php crm.php service-worker.js style.css config.example.php area-reservas.php clientes.php dashboard.php funcionarios.php historico.php logs.php mesas.php painel-reservas.php tipos-reserva.php trocar-senha.php`
  → arquivos do site (passo 5), para a `public_html`.

### Como instalar o app
- **Computador (Chrome ou Edge):** abra `crm.SEU-DOMINIO`, entre e clique em **Instalar app** no menu (ou no ícone de
  instalar na barra de endereço). O app ganha ícone na área de trabalho e no menu Iniciar e abre em janela própria.
- **Android (Chrome):** "Instalar app" no menu do CRM ou ⋮ → **Instalar app**.
- **iPhone (Safari):** Compartilhar → **Adicionar à Tela de Início**. O botão "Instalar app" mostra esse passo a passo.

### Testes (01/12/2026)
Montei no computador a mesma estrutura da Hostinger (`config.php` fora, site na `public_html` e app em `public_html/crm`), com
um banco MariaDB temporário e o servidor do PHP:
- Login no app: o atendente sem acesso recebeu o aviso e não entrou; o desenvolvedor entrou. Abrir `crm.php?abrir_cliente=5`
  sem login levou ao login e, depois dele, de volta à mesma tela. Um `voltar` apontando para outro site foi ignorado.
- Conversas, Funil, Envios, Relatórios, Ajustes do CRM e Limpar duplicados abriram sem erro de PHP.
- Uma mensagem simulada com foto chegou, a foto foi guardada em `crm-midia/` ao lado do `config.php` e apareceu na conversa.
  A resposta foi enviada (simulada) e não houve erro no console.
- O service worker do app registrou com escopo `/crm/` e o manifesto carregado é o do app. Na tela de celular (390px) não houve rolagem para o lado.
- O cron pela linha de comando rodou ("Nada a fazer agora") e o webhook respondeu (403 sem token, como esperado).
- No site, o item "CRM" do menu aponta para o app e o `crm.php` antigo redireciona para o app.
- **Não testado:** a instalação de verdade (o navegador automatizado não mostra o "Instalar"), o `.htaccess` (o
  servidor do PHP ignora esse arquivo) e a Hostinger.

## 💬 CRM: WhatsApp, Messenger e Instagram (API oficial da Meta)

Feito em 30/11/2026, a partir do CRM do Projeto-X (que é Node/TypeScript/PostgreSQL). Aqui foi **reescrito em PHP/MySQL**,
no mesmo padrão do resto da área do funcionário, levando as regras e o desenho do Projeto-X, não o código.

### Quem acessa

**Só o desenvolvedor nesta primeira fase**: todas as telas do CRM usam `exigirDesenvolvedor()` (nível 4 **e** usuário
`matheus.dias`, a mesma regra da tela Logs). Qualquer outro funcionário, inclusive nível superior, recebe 403 e não vê os
itens no menu nem os atalhos do WhatsApp nas outras telas. Para liberar à equipe no futuro, basta trocar
`exigirDesenvolvedor()` por `exigirNivel(...)` em `crm.php`, `crm-envios.php`, `crm-configuracoes.php` e `crm-midia.php`
e ajustar a condição em `menu-funcionario.php` e em `linkCrmContato()` (`auth.php`).

> A revisão de 01/12/2026 (integração com reservas e aniversários, envios em lote, automações e interatividade) está
> descrita na seção **"Revisão de 01/12/2026"**, mais abaixo. Onde ela mudou algo desta parte, vale o que está lá.

### Telas

- **CRM** (`crm.php`, item "CRM" no menu): caixa única com as conversas dos três canais.
  - **Lista** (esquerda): ícone do canal, nome (o do cliente cadastrado, se houver vínculo), prévia, hora, contador de
    não lidas e selos (Cliente, Encerrada, Descadastrado, etiquetas). Busca por nome, telefone, @usuário ou texto
    de mensagem; filtros por canal e etiqueta; abas **Todas, Não lidas, Abertas, Minhas, Encerradas**.
  - **Conversa** (centro): histórico em balões (do contato à esquerda, da equipe à direita), separador por dia, status
    de entrega (✓ enviada, ✓✓ entregue, ✓✓ azul lida, ❗ não enviada com o motivo, 🧪 simulada), modelos com nome e
    categoria, respostas "fora do CRM" (eco do que alguém respondeu pelo celular/caixa da Meta), notas internas
    (amarelas, o cliente não vê) e avisos do sistema. Fotos, áudios, vídeos e documentos aparecem dentro do balão.
  - **Compositor**: mostra até quando a resposta é livre. Enter envia, Shift+Enter quebra a linha e `/` abre as
    respostas rápidas (`{nome}` vira o primeiro nome do contato). No WhatsApp há também "Enviar modelo aprovado",
    com um campo por variável e a prévia do texto.
  - **Ações**: Assumir (vira o responsável, base da aba "Minhas"), Encerrar/Reabrir, Marcar como não lida e Ficha.
  - **Ficha** (direita): dados do contato, renomear, **cliente vinculado** (nome, telefone, churrascaria, aniversário,
    últimas 5 reservas, atalhos para Clientes e Nova reserva, desfazer vínculo), **vincular a um cliente** (busca por
    nome ou telefone), **cadastrar como cliente** (grava em `clientes` e entra no Histórico de alterações como
    "(pelo CRM)"), etiquetas e nota interna.
  - **Nova conversa** (só WhatsApp): telefone + modelo aprovado. Se a Meta recusar, a conversa nova não fica gravada e o
    motivo aparece em português.
  - Atualiza sozinho a cada 8 s, sem renovar a sessão (mesmo cabeçalho do dashboard). Abrir a conversa marca como
    lida. O título da aba mostra "(N)" com as não lidas. Quando o prazo de resposta abre ou fecha, a tela recarrega
    sozinha para trocar o compositor, desde que nada tenha sido digitado.
  - Celular: uma tela de cada vez (lista → conversa → ficha), com "Voltar". O botão flutuante "+ Nova reserva" fica
    escondido no CRM para não cobrir o botão de enviar. Telas médias (até 1200px): a ficha abre pelo botão "Ficha".
  - Com o Casarão Itaú escolhido no menu, os destaques ficam verdes como no resto do sistema.
- **CRM: configurações** (`crm-configuracoes.php`, menu Configurações): situação de cada credencial (só "Preenchido" e o
  fim do segredo, nunca o valor), **Testar conexão** do WhatsApp (nome verificado, número e qualidade) e da Página
  (nome e Instagram ligado), **Assinar eventos da Página**, URL do webhook com botão Copiar, último evento recebido e
  **Reprocessar eventos** com erro; **Modelos** (Sincronizar com a Meta, com categoria, situação e o motivo dos não
  suportados); **Custo estimado do WhatsApp** por mês; **Etiquetas** (nome + cor); **Respostas rápidas**;
  **Simulador de mensagem recebida** e "Apagar conversas de teste".

### Regras (as mesmas do Projeto-X)

- **Prazo do WhatsApp:** texto livre até 24 h depois da última mensagem do cliente; depois, só **modelo aprovado**
  (cobrado). A mensagem do cliente reabre o prazo.
- **Prazo do Messenger/Instagram:** livre até 24 h; das 24 h aos 7 dias, só uma pessoa responde, e a mensagem sai com a
  etiqueta **HUMAN_AGENT** da Meta (a tela avisa e o balão mostra "Atendimento humano"); depois de 7 dias, nada sai até
  a pessoa escrever de novo. Messenger e Instagram não têm modelos nem permitem iniciar conversa.
- **Descadastro:** se a mensagem inteira for "SAIR", "PARAR", "STOP", "descadastrar", "não quero mais receber"...
  (sem diferenciar acento e maiúscula), a conversa é encerrada, o contato fica bloqueado e recebe uma confirmação por
  escrito. Frase no meio de outro texto não conta. "Reativar envios" desfaz, com aviso no histórico da conversa.
- **Ligação com o cliente:** no WhatsApp, a conversa nova já é ligada ao cliente com o mesmo telefone (compara DDD + 8
  últimos dígitos, então funciona mesmo quando a Meta manda o número sem o nono dígito). Messenger/Instagram não
  informam telefone: a ligação é manual e vale para as próximas mensagens da pessoa.
- **Uma conversa por pessoa e canal**: quando a pessoa volta a escrever, a mesma conversa reabre.
- **Custo:** modelo de utilidade enviado dentro das 24 h é marcado como grátis; fora delas, cobrado. Marketing e
  autenticação são sempre cobrados. Simuladas e que falharam não entram. Os preços em dólar e o câmbio ficam no
  `config.php` (`CRM_PRECO_UTILIDADE_USD`, `CRM_PRECO_MARKETING_USD`, `CRM_PRECO_AUTENTICACAO_USD`, `CRM_DOLAR`,
  `CRM_IOF`); padrão: US$ 0,0068, US$ 0,0625, US$ 0,0068, R$ 5,40 e 3,5%.

### Segurança

- **Webhook** (`webhook-meta.php`, público, sem sessão): a verificação (GET) só responde com o `META_VERIFY_TOKEN`
  certo; o POST só é aceito com a assinatura `X-Hub-Signature-256` (HMAC-SHA256 do corpo com o `META_APP_SECRET`,
  comparada em tempo constante). Sem app secret configurado, **nada** é aceito. Corpo acima de 2 MB é recusado.
  Responde 200 na hora e processa depois (`fastcgi_finish_request`/`litespeed_finish_request`). Eventos de outro
  número ou de outra Página são ignorados. O reenvio da Meta não duplica nada (hash do corpo + id de cada mensagem).
- **Credenciais só no `config.php`** (fora da `public_html`), nunca no banco, no Git ou na tela.
- Nada de texto, telefone ou token vai para os logs. O erro da Meta vira uma frase curta em português (a mensagem bruta,
  que pode citar IDs da conta, nunca aparece na tela).
- **Arquivos** (`crm-midia.php`, só o desenvolvedor): o token nunca vai ao navegador; só baixa de hosts da Meta em HTTPS
  (fbcdn, fbsbx, cdninstagram, whatsapp.net), sem seguir redirecionamento, até 100 MB; o tipo é detectado pelo conteúdo
  e precisa estar numa lista (imagens, áudios, vídeos, PDF, Office, texto); `nosniff`, CSP que bloqueia tudo, e
  documento sempre como download. Uma cópia fica em `../crm-midia/` (**fora da `public_html`**, ao lado do
  `config.php`), porque a Meta apaga os arquivos depois de um tempo.
- Todas as ações da tela usam o token CSRF, como o resto do sistema.

### Arquivos novos e alterados

- `lib/Crm.php`: configuração, banco (`crmGarantirTabelas`), prazos (`crmJanela`), envio (`crmEnviarTexto`,
  `crmEnviarTemplate`), leitura do webhook (`crmProcessarPayload`, WhatsApp, Messenger e Instagram), status de
  entrega (nunca volta para trás: "lida" não vira "entregue"), descadastro, modelos (`crmAnalisarTemplate`,
  `crmSincronizarTemplates`) e custo (`crmCustoMes`).
- `lib/MetaApi.php`: chamadas à Graph API (envio, modelos, número, Página, perfil, arquivos) e tradução dos erros.
- `lib/CrmTela.php`: HTML da lista e do histórico (usado na página e na atualização automática).
- `crm.php`, `crm-configuracoes.php`, `crm-midia.php`, `webhook-meta.php`.
- `menu-funcionario.php`: item **CRM** e **Configurações → CRM: configurações**, só para o desenvolvedor.
- `schema.sql`: tabelas `crm_conversas`, `crm_mensagens`, `crm_eventos` (corpo bruto do webhook; os processados com
  mais de 30 dias são apagados sozinhos), `crm_templates`, `crm_etiquetas`, `crm_conversa_etiquetas` e
  `crm_respostas_rapidas`. **O sistema cria as tabelas sozinho** na primeira vez, sem precisar rodar SQL.
- `config.example.php`: variáveis do CRM (todas vazias = modo de teste).
- `style.css`: bloco "CRM" no fim do arquivo (classes `crm-*` e `.sr-only`). As páginas do CRM usam
  `style.css?v=20261130-1`.

### Modo de teste (como está agora)

Sem `WA_ACCESS_TOKEN`/`META_PAGE_TOKEN` no `config.php`, o CRM funciona normalmente, mas **nada sai para a Meta**: o
envio é gravado como "simulada" (🧪) e não entra no custo. Para testar, use **CRM: configurações → Simulador de
mensagem recebida** (passa pelo mesmo caminho do webhook) e depois **Apagar conversas de teste**.

### Como conectar à Meta (passo a passo)

1. **Gerenciador de Negócios** (business.facebook.com): crie ou use a conta da empresa e, de preferência, faça a
   verificação da empresa (aumenta os limites de envio).
2. **App da Meta** (developers.facebook.com → Meus apps → Criar app → tipo "Empresa"), ligado ao Gerenciador de
   Negócios. Adicione os produtos **WhatsApp** e **Messenger** (o Instagram entra pelo Messenger).
3. **Número do WhatsApp:** em WhatsApp → Configuração da API, adicione o número. ⚠️ O número usado na API **não pode
   continuar no app WhatsApp do celular**: ou se usa um número novo, ou se migra o atual (ele sai do app).
4. **Token permanente:** Gerenciador de Negócios → Usuários → **Usuários do sistema** → criar (Admin) → atribuir o app
   e a conta do WhatsApp → Gerar token com `whatsapp_business_messaging`, `whatsapp_business_management`,
   `pages_messaging`, `pages_show_list`, `pages_manage_metadata`, `instagram_basic` e `instagram_manage_messages`.
   O token da Página sai do mesmo Usuário do sistema (Página atribuída a ele).
5. Preencha no **`config.php` do servidor** (o que fica fora da `public_html`): `META_APP_SECRET` (App → Configurações
   → Básico), `META_VERIFY_TOKEN` (invente uma sequência longa), `WA_PHONE_NUMBER_ID`, `WA_WABA_ID`,
   `WA_ACCESS_TOKEN`, `META_PAGE_ID`, `META_PAGE_TOKEN` e, depois do teste da Página, `META_IG_ID`.
6. **Webhook:** copie a URL em CRM: configurações (`https://SEU-DOMINIO/webhook-meta.php`) e cadastre no app, em
   WhatsApp → Configuração (campo `messages`) e em Messenger → Configurações (Página: `messages`, `message_echoes` e
   `message_reactions`; Instagram: `messages` e `message_reactions`), com o mesmo token de verificação. Depois clique em
   **Assinar eventos da Página** (ele já pede `message_reactions` também).
7. **Testar conexão** nos dois cartões, **Sincronizar modelos** e mande uma mensagem de outro celular para conferir.
8. Instagram: a conta precisa ser **profissional**, ligada à Página, com "Permitir acesso às mensagens" ligado no app
   do Instagram (Configurações → Mensagens).
9. Enquanto o app da Meta estiver em modo de desenvolvimento, só quem tem papel no app conversa pelo Messenger/Instagram.
   Para o público, o app precisa passar pela **Análise do app** da Meta (permissões de mensagens).

### Testes feitos (30/11/2026)

Com MariaDB temporário (XAMPP, porta 3399), o schema importado do zero e uma **Graph API simulada** local (para exercitar
o envio de verdade, sem a Meta):

- Webhook: verificação com token certo (devolve o desafio) e errado (403); POST sem assinatura e com assinatura errada
  (403); assinado (200); reenvio do mesmo corpo e da mesma mensagem em outro corpo sem duplicar; número de outra conta
  ignorado; texto, imagem, Messenger e Instagram (com nome buscado no perfil); "Sair!" descadastrando e confirmando;
  status "lida" seguido de "entregue" sem voltar atrás.
- Tela em 1440px e 390px: conversa ligada sozinha ao cliente (número sem o nono dígito), reservas na ficha, envio de
  texto, prazo vencido mostrando só modelo (variáveis + prévia, marcado como cobrável), Messenger depois de 24 h saindo
  com `MESSAGE_TAG`/`HUMAN_AGENT`, Instagram depois de 7 dias sem compositor, resposta rápida com `{nome}`, vincular
  cliente, etiqueta, nova conversa recusada pela Meta (mensagem em português e nada gravado), atualização automática
  (mensagem nova aparece sem recarregar; prazo reaberto troca o compositor), ficha no celular.
- Configurações: credenciais mascaradas, sincronização de modelos (com os não suportados explicados), custo do mês,
  etiqueta e resposta rápida.
- Modo de teste sem credenciais: envio gravado como "simulada" e fora do custo.
- Atendente: 403 em `crm.php`, `crm-configuracoes.php`, `crm-midia.php` e na busca de clientes, sem o item no menu.
- Correção feita durante o teste: a atualização automática comparava o HTML novo com o da tela (que o navegador reescreve)
  e redesenhava o histórico a cada 8 s; passou a comparar uma assinatura (md5) do HTML vindo do servidor.
- **Não testado:** com a Meta de verdade (faltam conta, número e tokens), download real de arquivos da Meta e o
  `fastcgi_finish_request`/`litespeed_finish_request` da Hostinger.

### O que ficou de fora na primeira fase

Mensagens com botões, respostas automáticas/IA, transferência entre setores, funil de
eventos/orçamentos, relatórios, mensagens automáticas de reserva (confirmação, lembrete na véspera, aniversário) e acesso
da equipe. **Lembrete, confirmação pelo botão, parabéns, resposta fora do horário e campanhas entraram na revisão de
01/12/2026 (abaixo); envio de fotos, figurinhas e áudios entrou no fim deste README.**

## 💬 CRM: revisão de 01/12/2026 (reservas, aniversários, envios, automações e interatividade)

Revisão completa do CRM aproveitando o que o sistema já tem: a área de reservas, o telefone de boa parte dos clientes e as
datas de aniversário. Continua **só para o desenvolvedor**. Tudo foi testado num banco temporário e com uma Graph API
simulada (detalhes em "Testes feitos", no fim desta seção).

### Para quem atende: o que mudou na tela

- **Navegação do CRM**: "Conversas | Envios | Configurações" no topo das três telas, com o número de conversas esperando
  resposta. O item **CRM** do menu também mostra esse número (laranja). No celular, os itens fechados viram só ícone.
- **Painel do dia** (quando nenhuma conversa está aberta): quantos estão esperando resposta (e há quanto tempo o mais
  antigo), mensagens não lidas, reservas de hoje (pessoas e confirmadas), reservas de amanhã ainda a confirmar (com atalho
  **Enviar lembretes**), aniversariantes de hoje e dos próximos 7 dias (atalho **Enviar parabéns**) e a situação das
  automações e do cron. Cartão que pede ação fica destacado.
- **Lista de conversas**:
  - aba nova **Aguardando** (o cliente escreveu e ninguém da equipe respondeu; quem espera há mais tempo aparece primeiro),
    com contador; a aba **Não lidas** também ganhou contador;
  - selos novos: "Aguardando há 12 min", "Aniversário hoje / amanhã / em N dias" (até 7 dias) e "Reserva amanhã 20h"
    (próxima reserva em até 7 dias, achada pelo telefone);
  - a busca também acha pelo telefone do cliente ligado.
- **Conversa**:
  - **envio sem recarregar a página** (mensagem, nota, modelo e etiqueta). A mensagem aparece na hora como "enviando" e é
    trocada pela definitiva; se a Meta recusar, o texto volta para a caixa e o motivo aparece num aviso;
  - **rascunho por conversa** guardado no navegador: trocou de conversa e voltou, o texto continua lá (apaga ao enviar);
  - **respostas rápidas** com `/` ou pelo botão do raio; setas escolhem, Enter ou Tab usam. Variáveis: `{nome}` (primeiro
    nome), `{nome_completo}`, `{saudacao}` (bom dia/boa tarde/boa noite), `{churrascaria}`, `{atendente}` e, da próxima
    reserva do cliente, `{proxima_reserva}`, `{data_reserva}`, `{hora_reserva}` e `{pessoas}`. Se faltar valor (ex.: o
    cliente não tem reserva), um aviso pede para conferir o texto;
  - **prazo de resposta em contagem regressiva** ("Resposta livre por mais 3 h 12 min"), em laranja nas últimas 2 horas;
    quando acaba, a tela troca sozinha para o envio de modelo (se nada estiver digitado);
  - **modelo já preenchido**: cada variável vem do mapa do modelo (ex.: `{{1}}` primeiro nome, `{{3}}` dia da reserva) e a
    tela mostra antes de enviar se vai ser cobrado ("Grátis: modelo de utilidade dentro do prazo de 24 h" ou "Cobrado pela
    Meta: cerca de R$ 0,34 por mensagem"). O modelo de lembrete sai ligado à próxima reserva, para o botão funcionar;
  - **Retomar conversa**: depois das 24 h, o botão "Retomar com ..." abre o modelo de retomar já escolhido e preenchido;
  - contador de caracteres perto do limite; mensagens automáticas com o selo "Automática" e fundo azulado; alertas do
    sistema (ex.: pedido de cancelamento) em laranja.
- **Ficha do contato** (direita), agora começando pelo cliente:
  - **aniversário** (data, idade que vai fazer, "é hoje!" / "em 3 dias") com o botão **Enviar parabéns** (até 7 dias antes;
    depois de enviado mostra "Parabéns enviado em ...");
  - **resumo do cliente**: reservas, faltas ("não veio"), canceladas, última visita e valor das reservas que aconteceram;
  - **próximas reservas** em cartões (amarelo = a confirmar, verde = confirmada) com **Confirmar**, **Lembrete** (manda o
    modelo de lembrete com os botões), **Na mensagem** (põe os dados da reserva no texto) e **Cancelar** (com confirmação).
    O cartão mostra se o lembrete já foi enviado, entregue ou lido;
  - **Nova reserva sem sair da conversa**: o formulário vem preenchido com nome, telefone, casa e, lendo as últimas
    mensagens do cliente (até 3 dias), **data, hora, número de pessoas e tipo** — entende "mesa para 6 sábado às 20h",
    "amanhã 12:30, somos 4", "dia 15 às 8 da noite, eu e minha esposa", "20/12, 19h30, duas pessoas", "15 de janeiro" e
    "aniversário/confraternização/casamento/reunião". É só sugestão: a pessoa confere antes de criar. A reserva usa as
    mesmas regras do painel (mesas calculadas, histórico de alterações "(pelo CRM)", cliente salvo/atualizado pelo
    telefone, sem duplicar cadastro quando o telefone está escrito de outro jeito), a conversa é ligada ao cliente e, com
    "Avisar o cliente" marcado, ele recebe a confirmação (texto grátis dentro das 24 h; depois disso, o modelo de
    confirmação). Reserva no mesmo dia para o mesmo telefone pede "Criar mesmo assim". Data no passado é recusada.
    Sugestão que já virou reserva não aparece de novo;
  - reservas anteriores (com "N vieram", "Não veio" ou "Sem registro de presença"), etiquetas que ligam e desligam com um
    clique e nota interna sem recarregar.
- **Conversas antigas ligam sozinhas ao cliente**: se o cliente foi cadastrado depois de escrever (ex.: numa reserva feita
  pelo painel), a conversa do WhatsApp é ligada pelo telefone (no máximo a cada 2 minutos, com aviso na conversa).
- **Avisos de mensagem nova**: o botão **Avisos** (no topo) liga som e notificação do navegador; a escolha fica guardada no
  navegador. Com a aba à vista, aparece um aviso na tela com o nome e o começo da mensagem.
- **Atualização automática** a cada 5 s com a aba à vista (15 s quando está escondida).
- **Atalhos de teclado**: `Ctrl+K` busca, `Alt+↓`/`Alt+↑` próxima/anterior conversa, `Alt+A` abre quem espera há mais
  tempo, `?` mostra os atalhos, `Esc` fecha listas e a ficha.
- **Atalho a partir de outras telas** (só o desenvolvedor vê): ícone do WhatsApp ao lado do telefone em **Clientes**,
  **Painel de Reservas** (inclusive no resultado da busca) e **Dashboard** (reservas do dia e aniversariantes). Abre a
  conversa daquele telefone (com ou sem o nono dígito) ou a "Nova conversa" já preenchida. O endereço leva só o id
  (`crm.php?abrir_cliente=ID` / `crm.php?abrir_reserva=ID`), nunca o telefone, porque o endereço vai para o log técnico.
- **Nova conversa**: busca de cliente cadastrado para preencher telefone e nome; se o número já tem conversa (com ou sem o
  nono dígito), usa a mesma.

### Envios em lote (`crm-envios.php`, "Envios" no topo do CRM)

Tudo por **modelo aprovado**, que é a regra da Meta para a empresa puxar conversa. Abas:

- **Lembretes de reserva**: reservas ativas de um dia (padrão: amanhã), com setas de dia e filtro de casa. Vêm marcadas as
  pendentes com telefone bom; desmarcadas as já confirmadas e os telefones que parecem fixos; bloqueadas as que já
  receberam lembrete, sem telefone e de quem pediu para sair. Mostra a prévia da mensagem com os dados do primeiro que vai
  receber, os botões do modelo, o custo estimado (lembrete de utilidade para quem escreveu nas últimas 24 h é grátis) e
  envia com **barra de progresso**. "Usar como padrão" escolhe o modelo da tela para as automações.
- **Aniversariantes**: hoje, hoje + 6 dias ou o mês inteiro. Só os de hoje vêm marcados (os outros aparecem com "Faltam N
  dias" ou "O aniversário deste ano já passou"). Um parabéns por cliente por ano. Mostra idade e última reserva.
- **Campanha**: público montado com os clientes e as reservas — todos com telefone, aniversariantes de um mês, sem reserva
  há mais de N dias (com a opção de incluir quem nunca reservou), com reserva entre duas datas (sem contar quem não veio)
  ou com reserva num dia. "Ver público e prévia" mostra quem recebe, a mensagem e o custo; enviar exige marcar "Confirmo o
  envio para N pessoas, custo estimado de R$ X". Variável de texto fixo pode ser trocada na hora (ex.: o texto da promoção).
- **Histórico**: cada envio (lote) com enviados, falhas e o que está na fila, quem fez e se foi automático; o detalhe mostra
  cada pessoa com a situação no WhatsApp (enviada, entregue, lida) e o motivo das falhas. Botões **Continuar**,
  **Reenviar falhas** e **Cancelar fila**.

Regras dos envios:

- **Nunca manda duas vezes a mesma coisa**: lembrete por reserva e data (se a reserva mudar de dia, pode sair outro) e
  parabéns por cliente e ano, com chave única no banco. Duas abas ou o cron ao mesmo tempo não duplicam: cada envio é
  "reservado" (`UPDATE ... WHERE status = 'pendente'`) antes de sair.
- Quem pediu para sair nunca recebe, e o "SAIR" tira da fila o que ainda não saiu para aquele telefone.
- Telefone repetido recebe uma vez só; celular cadastrado sem o nono dígito ganha o 9; telefone com "+" na frente é tratado
  como de outro país (sem o "+", 10 ou 11 dígitos são do Brasil).
- Se a Meta pedir para ir mais devagar (limite de envio do número), o lote para e o resto sai na próxima rodada. Número sem
  WhatsApp vira falha com o motivo em português, sem deixar conversa vazia. Envio que ficou "enviando" por mais de 10
  minutos (o PHP caiu no meio) vira falha "confira a conversa antes de reenviar", para não arriscar mandar duas vezes.
- No máximo 1.000 por envio. Sem JavaScript, o envio cria o lote e manda as 10 primeiras; o resto sai pelo "Continuar" ou
  pelo cron.

### Botões do lembrete: o cliente confirma com um toque

O modelo de lembrete pode ter botões de resposta rápida ("Confirmar presença" / "Preciso cancelar"). Ao enviar, o CRM põe
em cada botão a identificação da reserva (`crm:reserva:<id>:<botão>`, o "payload" da Meta). Quando o cliente toca:

- **Confirmar**: a reserva fica **"Confirmado" no painel e no dashboard**; no Histórico de alterações aparece quem fez como
  "Cliente pelo WhatsApp (CRM)". A conversa recebe um aviso, o cliente recebe o agradecimento (texto configurável) e a
  conversa sai de "Aguardando" e de "Não lidas", porque não há nada para responder.
- **Cancelar**: por padrão, a equipe recebe um **ALERTA** na conversa e cancela com um clique na ficha; dá para ligar
  "cancelar sozinho". O cliente recebe a resposta configurada.
- Qualquer outro botão: aviso na conversa para alguém responder.
- O sentido do botão sai do texto dele (confirm..., sim, vou / cancel..., não vou, desmarcar / remarcar, alterar).
- **Segurança**: só mexe em reserva do **mesmo telefone** da conversa (um payload de outra reserva é recusado com aviso);
  reserva cancelada ou que já passou não é confirmada.

### Automações (CRM: configurações > Automações) — tudo começa desligado

- **Modelo de cada finalidade**: lembrete, aniversário, confirmação de reserva e retomar conversa.
- **Lembrete automático**: na hora escolhida (padrão 10:00), para as reservas de amanhã (ou de hoje, daqui a 2 ou 3 dias)
  com confirmação **pendente**.
- **Parabéns automático**: na hora escolhida (padrão 09:00), para os aniversariantes do dia.
- **Botões do lembrete**: confirmar sozinho (ligado por padrão), cancelar sozinho (desligado) e os textos das respostas.
- **Texto da reserva criada pelo CRM**.
- **Fora do horário**: resposta automática para quem escrever com a casa fechada (WhatsApp, Messenger e Instagram), **uma vez
  por período fechado** (só repete se a casa abriu depois do último aviso, como no Projeto-X). Horário por dia da semana,
  inclusive passando da meia-noite (ex.: 18:00 às 01:00). A conversa continua em "Aguardando" para alguém responder
  quando abrir. Mensagem automática nunca sai depois das 24 h (HUMAN_AGENT é só para pessoa).
- Nas automações, ninguém escolhe linha a linha: quem tem qualquer aviso (reserva já confirmada, telefone que parece fixo,
  aniversário que não é hoje) fica de fora.
- **Cron**: `crm-cron.php` roda o lembrete, o parabéns e a fila de envios. Só roda pela linha de comando (aberto pelo
  navegador responde 404). Na Hostinger: hPanel → Avançado → **Cron Jobs** → "Comando personalizado", a cada 15 minutos
  (`*/15 * * * *`), com `php /home/USUARIO/domains/SEU-DOMINIO/public_html/crm-cron.php` (o caminho exato aparece em
  Configurações, com botão Copiar). O botão **Rodar automações agora** faz a mesma coisa pela tela. As configurações mostram
  a última execução e o resumo. Uma trava do MySQL (`GET_LOCK`) impede duas execuções ao mesmo tempo, e cada automação roda
  uma vez por dia.

### Modelos (templates)

- A sincronização guarda os **botões** e mantém o **mapa de variáveis** — de onde vem cada `{{n}}`: primeiro nome, nome
  completo, saudação, churrascaria, dia/data/dia da semana/hora/pessoas da reserva, quem envia ou um texto fixo. O mapa é
  editado na tabela de modelos ("Salvar variáveis") e vale para a conversa, a nova conversa, os envios e as automações.
- Aceitos: modelos com botões de resposta rápida, link fixo e telefone. Continuam "não suportados": cabeçalho de mídia,
  variáveis nomeadas, link dinâmico e botão de código (COPY_CODE).
- Antes de enviar, as variáveis perdem quebra de linha, tabulação e 4+ espaços seguidos (a Meta recusa, erro 132018).
- **Modelos de exemplo** (modo de teste): "Criar modelos de exemplo" cria os 4 modelos abaixo como "aprovados de mentira" e
  já escolhe cada um para a sua finalidade, para testar tudo antes de conectar. Somem ao sincronizar com a Meta; um modelo
  real com o mesmo nome e idioma herda o mapa de variáveis. Com o WhatsApp conectado, modelo de exemplo não sai.

**Modelos sugeridos para criar na Meta** (WhatsApp Manager → Modelos de mensagem; idioma Português (BR)):

| Nome | Categoria | Texto | Botões |
|---|---|---|---|
| `lembrete_reserva` | Utilidade | Olá, {{1}}! Passando para lembrar da sua reserva na {{2}}: {{3}}, às {{4}}, para {{5}} pessoa(s). Podemos confirmar? | Resposta rápida: "Confirmar presença" e "Preciso cancelar" |
| `confirmacao_reserva` | Utilidade | Oi, {{1}}! Sua reserva na {{2}} está registrada: {{3}}, às {{4}}, para {{5}} pessoa(s). Se precisar mudar algo, é só responder esta mensagem. | — |
| `feliz_aniversario` | Marketing | Feliz aniversário, {{1}}! 🎉 Toda a equipe da {{2}} deseja um dia muito especial. Venha comemorar com a gente! | Resposta rápida: "Quero reservar" |
| `retomar_atendimento` | Utilidade | Olá, {{1}}! Aqui é da {{2}}. Vimos sua mensagem e queremos continuar seu atendimento. Podemos ajudar? | Resposta rápida: "Sim, pode continuar" |

Mapa: `{{1}}` primeiro nome, `{{2}}` churrascaria, `{{3}}` dia da reserva ("sábado, 06/12"), `{{4}}` hora ("20h") e `{{5}}`
pessoas. A Meta pede exemplos das variáveis ao criar e decide a categoria pelo conteúdo: o "retomar_atendimento" pode ser
aprovado como Marketing (mais caro), e qualquer oferta no texto do lembrete faz ele virar Marketing.

### Configurações: outras novidades

- Sumário com links para cada seção; seções puladas por link não ficam mais atrás do menu fixo.
- **Respostas rápidas**: "Adicionar respostas sugeridas" (ola, reserva, confirmada, aguarde, aniversario, obrigado — as que
  já existem com o mesmo atalho não mudam) e clique numa resposta para editar.
- **Simulador**: dicas para testar a sugestão de reserva; "Apagar conversas de teste" também apaga as criadas pelos envios
  simulados. No modo de teste, os botões dos modelos simulados no balão **simulam o toque do cliente** (ex.: "Confirmar
  presença" confirma a reserva), pelo mesmo caminho do webhook.

### Banco (versão 2, atualiza sozinho)

`crmGarantirTabelas()` guarda a versão do banco em `crm_ajustes` (chave `versao_banco`): com o banco já atualizado custa uma
consulta só por requisição. Ao subir os arquivos, a primeira tela do CRM (ou o webhook, ou o cron) cria/acrescenta:

- tabelas novas: `crm_ajustes` (configurações das automações e do horário; **as credenciais da Meta continuam só no
  `config.php`**), `crm_lotes` e `crm_envios` (envios em lote, com a chave única);
- colunas novas: `crm_conversas.ultima_msg_equipe_em` (base de "Aguardando", preenchida a partir das mensagens antigas na
  migração) e `aviso_ausencia_em`; `crm_mensagens.botoes`, `automatica` e `reserva_id` (com índice);
  `crm_templates.botoes`, `mapa_variaveis` e `exemplo`.
- Tudo também está no `schema.sql`. **Não precisa rodar SQL no phpMyAdmin.** Duas requisições migrando ao mesmo tempo não
  quebram (coluna/índice que já existe é ignorado).

### Arquivos da revisão

- **Novos**: `crm-envios.php` + `crm-envios.js` (envios em lote), `crm.js` (comportamento da tela de conversas, que antes
  ficava dentro do `crm.php`), `crm-cron.php` (automações pela linha de comando), `lib/CrmReservas.php` (reservas,
  clientes, aniversário, sugestão de reserva, criar/confirmar/cancelar reserva, botões do lembrete), `lib/CrmAutomacao.php`
  (ajustes, horário de atendimento, fora do horário, o que acontece depois de cada mensagem recebida e as automações) e
  `lib/CrmEnvios.php` (destinatários, mapa de variáveis, lote e fila, modelos de exemplo).
- **Alterados**: `crm.php` (reescrito), `crm-configuracoes.php`, `lib/Crm.php` (migração, envio com opções, botões,
  ligação automática ao cliente), `lib/MetaApi.php` (botões com payload, código do erro e detecção de limite),
  `lib/CrmTela.php` (selos, botões no balão, navegação), `webhook-meta.php` (carrega o histórico de alterações),
  `lib/Historico.php` (`registrarHistorico()` aceita, no fim, quem fez quando não é o funcionário logado — as chamadas
  antigas não mudam), `auth.php` (`linkCrmContato()`), `menu-funcionario.php` (número de "Aguardando" no item CRM),
  `dashboard.php` (o SELECT dos aniversariantes passou a trazer o `id`, e o ícone do CRM), `clientes.php`,
  `painel-reservas.php`, `schema.sql` e `style.css` (bloco "CRM: revisão de 01/12/2026" no fim).
- **Ordem do upload**: o `lib/` inteiro junto com as telas do CRM. `dashboard.php`, `clientes.php` e `painel-reservas.php`
  checam `function_exists('linkCrmContato')`, então não quebram se forem antes do `auth.php` novo — mas o ícone só aparece
  depois dele.
- **CSS**: `style.css?v=20261201-6` nas telas do CRM, Dashboard, Clientes e Painel de Reservas. O service worker guarda o
  CSS pela versão: sem trocar o número, o celular continua com o CSS antigo.

### Correções feitas na revisão

- As reservas da ficha eram procuradas pelo telefone escrito igualzinho ("(31) 98444-9047" não achava "31984449047");
  agora pela chave do telefone (DDD + 8 últimos dígitos).
- Conversa antiga não era ligada ao cliente cadastrado depois.
- Número de outro país com 11 dígitos (+1 415...) virava celular brasileiro; agora o "+" decide.
- Variável de modelo com quebra de linha era recusada pela Meta; agora é limpa antes.
- No celular, as tabelas largas alargavam a página (o texto para leitor de tela escapava da caixa com rolagem) e duas
  tabelas das configurações (credenciais e custo) não tinham rolagem própria.
- Com o envio de modelo aberto, o compositor ocupava a coluna inteira; agora rola por dentro e as mensagens continuam à
  vista. Com faixas de aviso no topo, a área do CRM passava do fim da tela; agora encolhe.
- O botão flutuante "+ Nova reserva" cobria a barra "Enviar" dos envios no celular.
- Encontrado e corrigido durante os testes: no lembrete automático, reserva já confirmada e telefone fixo só vinham
  desmarcados (e o automático mandaria para eles); agora ficam de fora.

### Testes feitos (01/12/2026)

Banco MariaDB temporário (porta 3399) começando com as tabelas do CRM **na versão 1**, dados de teste (clientes com
aniversário hoje e nos próximos dias, reservas de hoje, amanhã e passadas, falta e cancelamento), o site rodando com
`php -S` e uma **Graph API simulada** (responde envio de texto e modelo, lista de modelos com botões, número e Página, e
simula "número sem WhatsApp" e "limite de envio"):

- Migração v1 → v2 sozinha ao abrir o CRM (colunas, índice, tabelas, versão e "última resposta da equipe" preenchida); a
  conversa antiga foi ligada ao cliente cadastrado depois.
- 48 testes de linha de comando das funções puras: leitura de data/hora/pessoas/tipo em 11 frases, horário de atendimento
  (inclusive passando da meia-noite e "abriu entre"), aniversário (hoje, em 3 dias, 29/02, já passou), telefones (máscara,
  sem o 9, fixo, incompleto, outro país), sentido dos botões, variáveis e análise de modelos.
- Modo de teste: modelos de exemplo, respostas sugeridas, etiqueta, mensagem simulada com pedido de reserva → sugestão →
  reserva criada (mesas, histórico, cliente novo, conversa ligada, confirmação ao cliente); resposta rápida com variáveis;
  envio sem recarregar (a página não recarregou e o rascunho foi apagado); lembrete pela ficha → toque simulado em
  "Confirmar presença" → reserva "Confirmado", histórico "Cliente pelo WhatsApp (CRM)", agradecimento automático;
  etiqueta e nota sem recarregar; mensagem nova chegando → lista, contadores, título e aviso na tela sem recarregar;
  parabéns pela ficha; modelo com variáveis preenchidas e custo (grátis/cobrado).
- Envios: lembretes de amanhã (3 marcados, confirmada e fixo desmarcados, custo R$ 0,07 com 1 grátis) com barra de
  progresso e histórico; reenvio bloqueado ("Já enviado em"); aniversariantes da semana; campanha de inativos com
  confirmação obrigatória.
- Automações: fora do horário (uma resposta para duas mensagens seguidas); cron pela linha de comando (lembrete sem ninguém
  para receber, parabéns para 1, segunda rodada "Nada a fazer agora"); "Rodar automações agora" pela tela.
- Modo conectado (Graph API simulada): Testar conexão; sincronização (exemplos substituídos com o mapa mantido, botão de
  código "não suportado"); lembretes com botões levando `crm:reserva:<id>:<botão>`, um enviado, um "sem WhatsApp" (falha
  em português, sem conversa vazia) e um "limite" (lote pausado, o resto na fila); webhook assinado: verificação, token
  errado e assinatura errada (403), "Confirmar presença" confirmando a reserva certa, payload de reserva de outro
  telefone recusado, "Preciso cancelar" com alerta e resposta, status entregue/lida, Messenger com nome do perfil e resposta
  de fora do horário como `RESPONSE`; "SAIR" tirando da fila só o envio daquele número e o cron mandando o resto.
- Atendente (nível 1): 403 em todas as telas e ações do CRM (inclusive `crm-envios.php` e os atalhos), sem o item no menu e
  sem os ícones em Dashboard, Clientes e Painel; `crm-cron.php` pelo navegador: 404.
- Telas em 1440px e 390px: sem rolagem para o lado em nenhuma tela do CRM; atalhos de teclado; botão de avisos; nenhum erro
  de JavaScript no console e nenhum erro de PHP no log; os logs técnicos não guardam telefone, texto de mensagem nem token.
- **Não testado**: com a Meta de verdade (faltam conta, número, tokens e modelos aprovados), o Cron Job da Hostinger e o
  som/notificação num navegador com notificações liberadas (o de teste bloqueia).

### O que você precisa saber

- Subir para a Hostinger os arquivos novos e alterados listados acima (o `lib/` inteiro). As tabelas se atualizam sozinhas.
- Criar o **Cron Job** na Hostinger (a cada 15 minutos) com o comando que aparece em CRM: configurações > Automações.
- Ao conectar a Meta, criar os 4 modelos sugeridos (com os botões do lembrete), esperar a aprovação, **Sincronizar modelos**
  e conferir o modelo de cada finalidade e o mapa de variáveis.
- Conferir o **horário de atendimento** de cada dia antes de ligar a resposta de fora do horário (o padrão é 11:00 às 23:00
  todos os dias).
- As automações começam desligadas: ligar o lembrete e o parabéns automáticos só depois de testar com um número próprio.

## 🛠️ Correção 01/12/2026: CRM abria em branco em produção

- **Sintoma:** ao clicar em CRM no site no ar, a página `crm.php` ficava toda branca (erro 500 com `display_errors` desligado).
- **Causa (vista em Logs > Erros):** `SQLSTATE[HY000]: General error: 1267 Illegal mix of collations
  (utf8mb4_unicode_ci,COERCIBLE) and (utf8mb4_general_ci,COERCIBLE) for operation '='`, em `crmPainelDia()`
  (`crm.php`). A consulta dos aniversariantes comparava `DATE_FORMAT(data_nascimento, '%m-%d')` com o texto `'12-01'`.
  No MySQL da Hostinger o texto gerado pelo `DATE_FORMAT` e o parâmetro saem com collations diferentes, e o banco recusa
  a comparação. No XAMPP local as duas são iguais, por isso os testes não pegaram.
- **Correção:** o dia do aniversário passou a ser comparado como **número**, `MONTH(data_nascimento) * 100 + DAY(data_nascimento)`
  (ex.: 1º de dezembro = `1201`), sem texto e sem collation. Mudou em:
  - `crm.php` → `crmPainelDia()` (aniversariantes de hoje e contagem da semana no painel do dia);
  - `lib/CrmEnvios.php` → lista de aniversariantes do dia/semana em Envios (29/02 continua entrando em 28/02 nos anos comuns, como `229`).
- **Regra para o futuro:** não comparar texto gerado por função do MySQL (`DATE_FORMAT`, `CONCAT` etc.) com parâmetro;
  use número (`MONTH`, `DAY`, `YEAR`) ou compare direto com a coluna.
- **Para pôr no ar:** subir `crm.php` e `lib/CrmEnvios.php` para a `public_html`.

## 🛠️ Ajuste 01/12/2026: CRM em largura total e abas sem corte

- **Sintoma:** em telas largas o CRM ficava centralizado com faixas vazias dos lados (limite de 1600px), e as abas da lista
  (Todas, Aguardando, Não lidas, Abertas, Minhas, Encerradas) eram cortadas: "Minhas" e "Encerradas" sumiam para o lado,
  com a barra de rolagem escondida, sem ter como chegar nelas.
- **Correção (`style.css`):**
  - `.crm-container` agora ocupa 100% da largura da tela (tirado o `max-width: 1600px`);
  - `.crm-abas` passou a quebrar linha (`flex-wrap: wrap`) em vez de rolar para o lado escondido.
- **Cache:** a versão do CSS subiu para `style.css?v=20261201-7` em `crm.php`, `crm-envios.php`, `crm-configuracoes.php`,
  `clientes.php`, `dashboard.php` e `painel-reservas.php`, para o navegador baixar o CSS novo.
- **Teste:** conferido no navegador numa tela de 2000px: colunas encostam nas bordas e todas as abas aparecem.
- **Para pôr no ar:** subir para a `public_html` o `style.css` e esses 6 arquivos `.php`.

## 🛠️ Ajuste 01/12/2026: Envios e Configurações do CRM em largura total

- **Sintoma:** as telas **CRM: Envios** (`crm-envios.php`) e **CRM: Configurações** (`crm-configuracoes.php`) ficavam
  presas no limite de 1200px do `.container` do site, centralizadas e com faixas vazias dos lados.
- **Correção (`style.css`):** nova regra `.container.crm-config { max-width: none; width: 100%; padding: 0; }`. As duas
  telas usam `container crm-config`, então passam a ocupar a largura toda (fica só o respiro de 20px do `.painel-reservas`).
  O `.container` das outras páginas do site não muda.
- **Cache:** a versão do CSS subiu para `style.css?v=20261201-8` nas mesmas 6 páginas (`crm.php`, `crm-envios.php`,
  `crm-configuracoes.php`, `clientes.php`, `dashboard.php`, `painel-reservas.php`).
- **Teste:** página de teste com o mesmo layout: em 2000px o conteúdo vai de 20px a 1980px; em 390px (celular) não há
  rolagem lateral.
- **Para pôr no ar:** subir para a `public_html` o `style.css` e esses 6 arquivos `.php`.

## 🛠️ Ajuste 01/12/2026: largura das colunas do CRM ajustável (arrastar)

- **Pedido:** poder aumentar ou diminuir a área da ficha do cliente (coluna da direita) no CRM.
- **Como usar:** entre as colunas **lista | conversa | ficha** há um divisor (um tracinho cinza que fica vermelho ao passar
  o mouse). **Arraste** para aumentar ou diminuir a lista ou a ficha; a conversa ocupa o que sobrar.
  - **Duplo clique** no divisor volta ao tamanho padrão (lista 340px, ficha 300px).
  - Pelo teclado: Tab até o divisor, **setas ←/→** mudam 20px (com **Shift**, 60px) e **Delete** volta ao padrão.
  - A largura fica **guardada no navegador** (localStorage `crm:largura:lista` e `crm:largura:ficha`), então continua igual
    ao recarregar ou trocar de conversa. Cada computador/navegador tem a sua.
- **Limites:** lista de 240 a 640px, ficha de 240 a 720px, e a conversa nunca fica com menos de 360px. Se uma largura
  guardada num monitor grande não couber numa tela menor, as colunas encolhem sozinhas (sem apagar o que foi salvo).
- **Telas médias (até 1200px):** o divisor da ficha só aparece quando a ficha é aberta pelo botão "Ficha".
  **Celular (até 900px):** sem divisores, continua uma tela de cada vez.
- **Arquivos:** `style.css` (colunas usam as variáveis `--crm-largura-lista` / `--crm-largura-ficha` e estilo do `.crm-divisor`)
  e `crm.js` (cria os divisores, arraste com pointer events, teclado, limites e reposicionamento ao redimensionar a janela
  ou abrir/fechar a ficha). Sem JavaScript, valem as larguras padrão.
- **Cache:** `style.css?v=20261201-9` nas 6 páginas (`crm.php`, `crm-envios.php`, `crm-configuracoes.php`, `clientes.php`,
  `dashboard.php`, `painel-reservas.php`) e `crm.js?v=20261201-2` no `crm.php`.
- **Teste (página de teste com o mesmo layout e o `crm.js` de verdade):** em 1600px, arrastar a ficha 200px para a esquerda
  a deixou com 500px; arrastar a lista até o fim parou em 640px; duplo clique voltou a 340px; setas e Shift+seta funcionaram;
  as larguras voltaram depois de recarregar; em 1300px larguras grandes salvas encolheram mantendo a conversa com 360px;
  em 1100px o divisor da ficha só aparece com a ficha aberta; em 390px não há divisores nem rolagem lateral. Sem erros no console.
- **Para pôr no ar:** subir para a `public_html` o `style.css`, o `crm.js` e esses 6 arquivos `.php`.

## 💬 CRM 01/12/2026: figurinhas, fotos e áudios (ver, receber e enviar)

- **Pedido:** ver, receber e enviar figurinhas, imagens e áudios no CRM.
- **Recebidos (os três canais):**
  - **Figurinha** agora é um tipo próprio (antes aparecia como foto). Aparece solta, sem balão, como no WhatsApp. No Messenger,
    a figurinha chega como imagem com `sticker_id` e é reconhecida. O coração do Instagram (`like_heart`) vira ❤️.
  - **Várias fotos de uma vez** no Messenger/Instagram: antes só a 1ª entrava. Agora cada anexo vira um balão
    (o id fica `mid#2`, `mid#3`... para não duplicar quando a Meta reenvia).
  - **Foto:** clique amplia na própria tela, com botões de baixar, abrir em outra aba e fechar (Esc). Ctrl+clique continua
    abrindo em outra aba.
  - **Áudio:** botão de velocidade **1× → 1,5× → 2×** (guardada no navegador em `crm:velocidade-audio`), botão de baixar e
    só um áudio tocando por vez. Enquanto um áudio ou vídeo toca, a atualização automática não redesenha o histórico,
    para o som não parar.
  - Se o arquivo não abrir (expirou na Meta ou modo de teste), aparece um aviso no lugar.
- **Enviar (compositor da conversa):**
  - **📎 Anexar** foto, vídeo, áudio ou documento. Também dá para **arrastar o arquivo** para a conversa ou **colar** (Ctrl+V)
    um print ou foto copiada. Antes de enviar aparece uma **prévia** com o tamanho e um X para tirar (ou Esc). O texto
    digitado vira a **legenda** (WhatsApp: foto, vídeo e documento). No Messenger/Instagram, que não têm legenda, o texto
    sai logo depois como mensagem.
  - Uma foto que o canal não aceita é **convertida para JPG no navegador**: WEBP/GIF no WhatsApp ou foto acima do limite.
    O lado maior fica com até 2560 px.
  - **🙂 Figurinhas:** um painel com as figurinhas já recebidas ou enviadas, sem repetir as que têm o mesmo conteúdo.
    Um clique reenvia. Pelo **"Criar de uma imagem"** ou pelo **"Transformar em figurinha"** da prévia, qualquer foto vira
    figurinha 512×512 com fundo transparente: WEBP de até 100 KB para o WhatsApp e o Messenger, PNG para o Instagram.
    A API do Messenger e a do Instagram não enviam figurinha de verdade, então nesses canais ela chega como imagem.
  - **🎤 Gravar áudio:** o microfone aparece no lugar do botão de enviar quando o campo está vazio, como no app do WhatsApp.
    Enquanto grava, a barra mostra o tempo e o volume, com **lixeira** (Esc) e **"Enviar áudio"** (Enter). O limite é de
    10 minutos. Na primeira vez, o navegador pede permissão para usar o microfone.
    - **WhatsApp** só aceita OGG/Opus. O Chrome e o Edge gravam em WebM/Opus, e o `crm-midia.js` **reembala em OGG sem
      recodificar**, com a mesma qualidade. O Firefox já grava em OGG.
    - **Messenger e Instagram** recebem **WAV 16 kHz mono**, porque o Instagram não aceita OGG nem WebM, e o MP4 que o
      Chrome grava tem Opus por dentro. Um minuto de áudio fica com uns 1,9 MB.
    - **Safari**, que não grava WebM, grava MP4/AAC, aceito nos três canais.
    - Se o envio falhar, o áudio fica na prévia para ouvir e tentar de novo.
- **Como sai para a Meta (`lib/MetaApi.php`):**
  - **WhatsApp:** o arquivo sobe para `/{phone_number_id}/media` (multipart) e a mensagem sai com o id recebido. O tipo
    pode ser `image`, `sticker`, `audio`, `video` ou `document`.
  - **Messenger:** o arquivo vai junto na própria chamada `/{page_id}/messages`, em multipart no campo `filedata`.
  - **Instagram:** a API só aceita um **link**. O arquivo é copiado para `../crm-midia/publico/<48 letras aleatórias>.<ext>`,
    fora da `public_html`, e a Meta o busca em `crm-arquivo.php?t=...`. Esse endereço é público, porque a Meta não faz
    login, mas o nome aleatório funciona como senha. Ele vale 24 h, e os arquivos vencidos são apagados no envio seguinte.
    O endereço do site é descoberto pela própria requisição. Se precisar fixar, use `$CRM_URL_PUBLICA = 'https://seusite.com.br';`
    no `config.php`.
  - **Limites e formatos de cada canal** (`crmMidiaRegras()` em `lib/CrmMidia.php`), conferidos no navegador e no servidor:

    | Canal | Foto | Figurinha | Áudio | Vídeo | Documento |
    |---|---|---|---|---|---|
    | WhatsApp | JPG/PNG até 5 MB | WEBP 512×512 até 100 KB (animada até 500 KB) | OGG, MP3, M4A, AAC, AMR até 16 MB | MP4/3GP até 16 MB | PDF, TXT, Word, Excel até 25 MB |
    | Messenger | JPG/PNG/GIF/WEBP até 25 MB | vai como imagem | OGG, MP3, M4A, AAC, WAV até 25 MB | MP4 até 25 MB | até 25 MB |
    | Instagram | JPG/PNG/GIF até 8 MB | PNG, vai como imagem | M4A, AAC, WAV até 25 MB | MP4 até 25 MB | não aceita |

  - Também existe o limite de upload do PHP do servidor (`upload_max_filesize`/`post_max_size`). O CRM lê esse limite e avisa
    antes de enviar. O tipo do arquivo é sempre conferido pelo conteúdo (`finfo`), nunca pelo nome.
  - As regras de envio são as mesmas do texto: o prazo de 24 h (no Messenger/Instagram, depois disso só com HUMAN_AGENT até
    7 dias) e o bloqueio de quem pediu para sair. Cada envio fica no log de auditoria como `crm_midia_enviada`, com tipo,
    tamanho e se deu certo, sem o conteúdo.
- **Cópia dos arquivos:** tudo o que é enviado também fica em `../crm-midia/<id da mensagem>.bin`, fora da `public_html`,
  para aparecer no histórico. Os arquivos recebidos continuam sendo baixados da Meta na primeira vez que alguém abre.
- **Simulador** (Configurações > Simulador) agora aceita um **arquivo** (foto, áudio, vídeo ou documento) e tem a opção
  **"É uma figurinha"**, para testar o recebimento sem a Meta.
- **Arquivos:**
  - novos: `lib/CrmMidia.php` (regras, cópia local, envio e figurinhas recentes), `crm-midia.js` (tela) e `crm-arquivo.php`
    (link do Instagram);
  - alterados: `lib/MetaApi.php` (multipart e envio de arquivo), `lib/Crm.php` (figurinha e vários anexos no webhook),
    `lib/CrmTela.php` (balões), `crm.php` (ações `enviar_midia` e `enviar_figurinha`, `?acao=figurinhas` e compositor),
    `crm.js` (ponte `window.CrmApi`), `crm-midia.php` (usa o `lib/CrmMidia.php`), `crm-configuracoes.php` (simulador) e
    `style.css`.
- **Cache:** `style.css?v=20261201-10` nas 6 páginas do CRM, Clientes, Dashboard e Reservas; `crm.js?v=20261201-3` e
  `crm-midia.js?v=20261201-3` no `crm.php`.
- **Testes (01/12/2026)**, feitos com MariaDB temporário, servidor PHP local e Chromium:
  - **Recebimento pelo simulador:** foto, figurinha e áudio OGG no WhatsApp; figurinha e MP3 no Messenger. A figurinha
    apareceu sem balão e o áudio com velocidade (1,5× aplicado de verdade). A foto ampliou e fechou com Esc.
  - **Envio em modo de teste:** foto WEBP convertida em JPG com legenda, foto transformada em figurinha WEBP 512×512,
    MP3 e reenvio de figurinha pelo painel. O painel mostrou só as figurinhas diferentes.
  - **Gravação:** feita com um microfone simulado no Chromium. A gravação WebM do Chrome virou OGG/Opus válido (o `ffprobe`
    leu 3,3 s de Opus). No Messenger e no Instagram virou WAV PCM 16 kHz mono.
  - **Envio para uma Graph API simulada** (local, com credenciais falsas):
    - WhatsApp: `POST /media` multipart e depois `/messages` com `image`+`caption`, `sticker` e `audio` pelo id;
    - Messenger: multipart com `filedata`, e a legenda saiu depois como texto;
    - Instagram: link `https://.../crm-arquivo.php?t=...` para JPG, PNG da figurinha e WAV.
  - **Instagram:** um OGG escolhido foi recusado já no navegador com "Formato não aceito pelo Instagram".
  - **`crm-arquivo.php`:** devolveu o arquivo com o nome certo (200, `audio/wav`). Devolveu 404 para `../config.php` e para
    um nome inexistente. Sem login, `crm-midia.php` e `?acao=figurinhas` redirecionam para o login.
  - **Celular (390px):** prévia, compositor e painel de figurinhas sem rolagem para o lado.
  - **Correções durante o teste:**
    - os áudios sumiam depois de cada atualização da tela, porque o aviso de "indisponível" usava um estado que o navegador
      tem logo depois de criar o elemento;
    - no Chrome, a gravação para Messenger/Instagram saía em MP4 com Opus por dentro e passou a sair em WAV.
- **Não testado:** com a Meta de verdade (faltam conta, número e tokens) e com um microfone de verdade (só simulado).
- **Para pôr no ar:** subir para a `public_html`:
  - os arquivos novos `crm-midia.js`, `crm-arquivo.php` e `lib/CrmMidia.php`;
  - os alterados `crm.php`, `crm.js`, `crm-midia.php`, `crm-configuracoes.php`, `style.css`, `lib/MetaApi.php`, `lib/Crm.php`
    e `lib/CrmTela.php`;
  - `clientes.php`, `dashboard.php`, `painel-reservas.php` e `crm-envios.php`, só pela versão nova do CSS.
  - A pasta `crm-midia/`, ao lado da `public_html`, é criada sozinha. Não há mudança no banco.

## 😀 CRM 01/12/2026: todos os emojis e reações (WhatsApp, Messenger e Instagram)

Pedido: receber e enviar todos os emojis que o WhatsApp, o Instagram e o Messenger têm hoje.

- **Receber:** emoji é texto comum (UTF-8). O banco já era `utf8mb4` e o texto já chegava inteiro. O problema era a
  **tela**: o Windows não desenha bandeiras (🇧🇷 virava "BR") nem os emojis mais novos. Agora o `crm.php` carrega a fonte
  **Noto Color Emoji** (Google Fonts). Ela é baixada em partes, só as que a página usa, e passa a valer para a página
  inteira do CRM: mensagens, lista, ficha e campos.
  - O `crm-emojis.js` marca cada emoji das mensagens, da lista e do título com `span.crm-emoji`. Isso cobre tom de pele,
    família (ZWJ), bandeiras, bandeiras de região e teclas (1️⃣). ©, ® e ™ sem o seletor de emoji continuam como texto,
    como no WhatsApp.
  - **Mensagem só com 1 a 3 emojis aparece grande**, como no app.
- **Enviar: seletor de emojis** (botão 🙂 do compositor; as figurinhas passaram para o ícone de nota ao lado):
  - **1.914 emojis** (Unicode Emoji até a versão 17.0) em 8 abas: Smileys e pessoas, Animais e natureza, Comidas e
    bebidas, Atividades, Viagens e lugares, Objetos, Símbolos e Bandeiras. Também tem a aba **Recentes**, guardada no
    navegador.
  - **Busca em português** (nomes e palavras-chave do CLDR do Unicode, sem acento) mais palavras da churrascaria, por
    exemplo: joinha, picanha, chopp, parabéns, reserva, endereço, estacionamento, pix.
  - **Tom de pele** (6 bolinhas) vale para todos os emojis que têm tom e fica guardado.
  - O painel fica aberto para escolher vários emojis em sequência; Esc fecha. O emoji entra onde estava o cursor.
- **Atalho `:nome`:** digitar `:joinha`, `:picanha` ou `:brasil` no campo de mensagem sugere até 8 emojis. As setas
  escolhem, Enter ou Tab usam e Esc fecha. O Enter usa a sugestão e não envia a mensagem.
- **Reações** (como o "segurar a mensagem" do celular):
  - **Recebidas:** a reação do cliente aparece embaixo do balão, nos três canais. Ela sobe a conversa na lista com a
    prévia "Reagiu com 👍", mas não conta como não lida e não reabre o prazo de 24 h. Se o cliente tirar a reação, ela some.
    Só vale se a mensagem for da mesma pessoa que reagiu.
  - **Enviadas:** o rostinho ao lado de cada balão abre a barra 👍 ❤️ 😂 😮 😢 🙏. O "+" abre o seletor completo.
    - Clicar na sua reação (no balão ou de novo na barra) tira a reação.
    - **WhatsApp:** qualquer emoji, em mensagens de até 30 dias.
    - **Instagram:** só ❤️, porque a API (`sender_action: react`) só tem "love".
    - **Messenger:** a API não deixa a Página reagir, então o rostinho não aparece. As reações do cliente aparecem normalmente.
    - Só dentro das 24 h da última mensagem do cliente, e nunca para quem pediu para sair.
    - Em mensagem de teste (simulada), a reação fica só no CRM.
  - Fica no log de auditoria como `crm_reacao_enviada`.
- **Simulador** (Configurações): a opção nova **"É uma reação"** faz o emoji escrito reagir à última mensagem da conversa
  daquele contato, para testar sem a Meta.
- **Banco (versão 3, atualiza sozinho):** as colunas `reacao_cliente` e `reacao_equipe` em `crm_mensagens`.
- **Webhook:** o WhatsApp manda a reação como mensagem `type: reaction`. Messenger e Instagram mandam o evento `reaction`
  e precisam do campo **`message_reactions`** assinado no app. O botão "Assinar eventos da Página" já o pede, e o passo 6
  de "Como conectar à Meta" foi atualizado.
- **Atualizar a lista de emojis** (quando sair versão nova e os celulares já mostrarem): siga o comando no topo de
  `ferramentas/gerar-emojis.js` (baixa `emoji-test.txt` do Unicode e os nomes em português do CLDR, e gera o
  `crm-emojis-dados.js`). Depois suba o `VERSAO_DADOS` no `crm-emojis.js`. A versão 18.0, de 2026, ficou de fora porque a
  maioria dos celulares e a fonte ainda não a desenham. Emoji mais novo que o cliente mandar chega e é guardado do mesmo
  jeito; só não está no seletor.
- **Arquivos:**
  - novos: `crm-emojis.js` (seletor, `:nome`, reações e desenho), `crm-emojis-dados.js` (lista gerada, ~200 KB, baixada
    só quando o seletor abre ou alguém digita `:`) e `ferramentas/gerar-emojis.js` (só roda no computador; não precisa ir
    para o servidor);
  - alterados: `lib/Crm.php` (reações no webhook, `crmEmojiValido`, `crmRegistrarReacao`, `crmEnviarReacao`, banco v3),
    `lib/MetaApi.php` (`metaWaEnviarReacao`, `metaInstagramReagir` e `message_reactions` na assinatura), `lib/CrmTela.php`
    (reações e rostinho nos balões), `crm.php` (ação `reagir`, fonte, botão de emojis e atalho), `crm-configuracoes.php`
    (simulador) e `style.css`.
- **Cache:** `style.css?v=20261201-11` nas 6 páginas que o usam; `crm-emojis.js?v=20261201-1`.
- **Testes (01/12/2026)**, feitos com MariaDB temporário, servidor PHP local, Graph API simulada e Chromium:
  - Mensagem recebida com 👋🏽 🥩🔥 🇧🇷 👨‍👩‍👧‍👦 1️⃣ e ©: todos os emojis coloridos, inclusive a bandeira (também na lista e na
    ficha), e o © ficou como texto. Um "😍" sozinho apareceu grande.
  - **Seletor:**
    - a busca "picanha" achou 🍖 🥩, e "brasil" achou 🇧🇷;
    - com o tom 3, "joinha" virou 👍🏽;
    - os emojis entraram no texto, o microfone deu lugar ao botão de enviar, e a mensagem chegou na API com os emojis
      certos.
  - **`:joinh` + Enter** trocou por 👍🏽 e não enviou nada.
  - **Reações:**
    - WhatsApp: com ❤️ e com 🤤 (pelo "+") saiu `type: reaction` com o `message_id` certo; tirar a reação saiu com
      `emoji: ""`;
    - Instagram: ❤️ saiu como `sender_action: react` com `reaction: love`, e 👍 foi recusado com aviso;
    - Messenger: sem rostinho, e o envio é recusado.
  - **Recebimento de reações:**
    - a reação simulada 🙏🏾 apareceu no balão e na prévia da lista;
    - as reações do Instagram e do Messenger (`react`/`unreact`) entraram e saíram;
    - "abc" foi ignorado, e a reação de outro número na mesma mensagem não valeu.
  - **Celular (390px):** o seletor coube na tela, sem rolagem para o lado. O console não mostrou erros.
- **Não testado:** com a Meta de verdade (faltam conta, número e tokens).
- **Para pôr no ar:** subir para a `public_html`:
  - os novos `crm-emojis.js` e `crm-emojis-dados.js`;
  - os alterados `crm.php`, `crm-configuracoes.php`, `style.css`, `lib/Crm.php`, `lib/MetaApi.php` e `lib/CrmTela.php`;
  - `clientes.php`, `dashboard.php`, `painel-reservas.php` e `crm-envios.php`, só pela versão nova do CSS;
  - se ainda não subiu, os arquivos da etapa de figurinhas, fotos e áudios (seção anterior).
  - O banco se atualiza sozinho no primeiro acesso.

---

## 🛠️ Ajuste 01/12/2026: botões do campo de mensagem do CRM em grade 2×2

- Os quatro botões ao lado do campo de mensagem (⚡ respostas rápidas, 📎 anexo, 🙂 emojis e figurinhas) ficavam lado a lado e ocupavam cerca de 164px. Agora ficam em **duas linhas de dois** (⚡ 📎 / 🙂 figurinha), em botões de 32px, e ocupam cerca de 68px. O campo de texto ganhou quase 100px de largura.
- No celular (até 600px), os botões ficam com 30px, na mesma grade.
- Microfone e enviar continuam iguais, à direita do campo.
- Só mudou o CSS (`.crm-ferramentas` em `style.css`). A versão do CSS passou para `20261201-12` em `crm.php`, `crm-envios.php`, `crm-configuracoes.php`, `clientes.php`, `dashboard.php` e `painel-reservas.php`, para o navegador não usar o CSS antigo guardado.
- Teste: página de teste com o mesmo HTML do compositor e o `style.css` real; os quatro botões apareceram em 2×2 ao lado do campo.
- Para subir à Hostinger: `style.css` e as seis páginas acima.

## 🔎 Revisão em produção 01/12/2026: erros, navegação e melhorias do CRM

Revisão feita no Chrome, logado como desenvolvedor no site em produção, passando por Dashboard, Reservas, Clientes, Mesas, Tipos de Reserva, Funcionários, Histórico, Logs e todas as telas do CRM (Conversas, Nova conversa, abas da lista, busca, emojis, figurinhas, respostas rápidas, atalhos, Envios com as quatro abas e Configurações). Nada foi enviado nem alterado em produção: só leitura e cliques que não gravam nada.

Como foi checado:
- **Logs > Erros** antes e depois da visita: nenhuma página gerou erro novo no servidor, só a própria tela de Logs (bug 2 abaixo).
- **Console do Chrome (F12)** no CRM e no Dashboard: nenhum erro de JavaScript.

### Bugs encontrados e corrigidos

1. **Uma aba esquecida derrubava a sessão de quem estava trabalhando em outra aba.** Cada aba guardava a última atividade no `sessionStorage`, que é separado por aba. Uma aba parada há 1 hora chamava `logout.php` e encerrava a sessão inteira. Aconteceu durante a própria revisão.
   - Correção em `sessao.js`: a última atividade agora fica no `localStorage`, que é dividido entre as abas. As abas se avisam pelo evento `storage` e, antes de sair, cada aba confere se houve atividade em outra.
   - Teste com duas abas e tempo limite de 6 s: com atividade na aba B, a aba A não saiu. Com as duas paradas, as duas saíram no tempo certo.
2. **Logs: aviso `Undefined variable $pdo` a cada visita.** O `logs.php` não abre o banco de propósito, mas o menu tentava contar as conversas do CRM. Correção: `menu-funcionario.php` só conta quando existe conexão.
3. **Funcionários: excluir quem tem reservas dava erro fatal** (página em branco, `1451 foreign key` no log de 27/11). Agora aparece a mensagem: "não pode ser excluído porque tem reservas ou tipos de reserva no nome dele; use Desativar".
4. **Funcionários: o Chrome preenchia o formulário "Cadastrar funcionário" com o usuário e a senha de quem estava logado.** Um clique em Cadastrar criaria um funcionário com a sua senha. Os campos agora usam `autocomplete="off"` (usuário) e `autocomplete="new-password"` (senha), no cadastro e na edição.
5. **Reservas: o botão "Imprimir reservas do dia" quase não aparecia** (contorno vermelho sobre o cabeçalho vermelho escuro). Agora é branco translúcido e fica branco ao passar o mouse.
6. **CRM: o painel de atalhos (⌨) empurrava a tela para baixo** e o campo de mensagem saía da tela. Agora flutua por cima e fecha com um clique fora.
7. **CRM > Envios > Aniversariantes: a coluna "Última reserva" mostrava reservas futuras sem aviso.** Agora a data futura vem com o selo "marcada".
8. **CRM > Configurações > Horário: o texto para leitores de tela dizia "Abre na sábado" e "Abre na domingo".** Corrigido para "no".
9. **Páginas com CSS antigo:** Funcionários, Mesas, Tipos de Reserva, Histórico, Logs, Trocar senha e a tela de login pediam `style.css` de junho e novembro, e o navegador podia mostrar o visual antigo. Todas agora usam `style.css?v=20261201-13`.

### Melhoria feita junto
- **Erros de JavaScript agora chegam em Logs > Erros.** Antes eles só apareciam no console de quem usava, e o desenvolvedor nunca via. `logger.js` registra `error` e `unhandledrejection`, com no máximo 10 por página, junto com a página, o arquivo e a linha.

### Observações que não são bugs de código
- O log tinha muitos avisos `Undefined array key "ordenacao"` em `painel-reservas.php` (linha 252), de 26 e 27/11. A versão atual já trata isso e não houve aviso novo depois.
- Os erros `1267 Illegal mix of collations` do CRM são de antes da correção de 01/12, já publicada.
- Alguns clientes têm telefone antigo com 8 dígitos, como (31) 9760-2511. A Meta costuma aceitar o número sem o 9, mas, se algum envio falhar, o motivo aparece em Envios > Histórico.
- Há cliente cadastrado com o telefone no lugar do nome, como "31 994504084".

### Sugestões para o CRM
As seis primeiras foram feitas em 01/12/2026: veja a seção "CRM 01/12/2026: casa escolhida, abas, reservas a confirmar e sugestões" logo abaixo.
- **Respeitar a casa escolhida no topo** (Pampulha / Casarão / Todos). O painel do CRM soma as duas casas (11 reservas hoje) enquanto o Dashboard com "Pampulha" mostra 8. Envios também começa em "As duas casas". O mesmo vale para Mesas e Histórico.
- **Trocar de aba (Aguardando, Abertas...) sem fechar a conversa aberta** e sem perder o texto da busca.
- **Painel inicial do CRM:** usar o espaço vazio para listar as reservas de hoje e de amanhã sem confirmação, com o botão "Conversar".
- **Respostas rápidas e etiquetas estão vazias.** Vale clicar em "Adicionar respostas sugeridas" e criar as etiquetas Evento, Orçamento e Reclamação.
- **Campanha:** mostrar só os campos do público escolhido. Hoje Mês, Dias, De/Até e Dia aparecem todos juntos.
- **Telefone de exemplo** nos formulários: trocar "(31) 98444-9047", que parece um número real, por "(31) 9XXXX-XXXX".
- **Avisos com som** começam desligados: ligar no botão "Avisos" do CRM para ser avisado quando chegar mensagem.

### Arquivos alterados
`sessao.js`, `logger.js`, `auth.php` (versão dos dois scripts), `menu-funcionario.php`, `funcionarios.php`, `crm.js`, `crm.php` (versão do `crm.js`), `crm-envios.php`, `crm-configuracoes.php`, `style.css` e, só pela versão do CSS: `area-reservas.php`, `clientes.php`, `dashboard.php`, `painel-reservas.php`, `historico.php`, `logs.php`, `mesas.php`, `tipos-reserva.php` e `trocar-senha.php`. Não há mudança no banco.

## 🏠 CRM 01/12/2026: casa escolhida, abas, reservas a confirmar e sugestões
Melhorias pedidas depois da revisão em produção.

### A casa escolhida no topo agora vale também aqui
A escolha Pampulha / Casarão Itaú / Todos do menu (função `nomeChurrascariaSelecionada()`, guardada na sessão) passou a filtrar:
- **Painel do dia do CRM** (`crm.php`, `crmPainelDia($pdo, $casa)`): reservas de hoje e de amanhã, lembretes enviados (pela reserva do envio), aniversariantes do dia e da semana e parabéns enviados (pelo cadastro do cliente). Uma linha embaixo do título diz qual casa está valendo. A **lista de conversas não é filtrada**, porque o número do WhatsApp atende as duas casas; a ficha do cliente também mostra as reservas das duas casas, cada uma com o nome da casa. A fila de envios é uma só.
- Os cartões do painel levam a casa junto: "reservas hoje" abre Reservas na casa escolhida (com "Todos", `casas=ambas`), "Enviar lembretes" e "Enviar parabéns" abrem Envios já com a casa.
- **Envios** (`crm-envios.php`): sem `?casa=` no endereço, ou ao trocar a casa pelo menu (`?churrascaria=`), começa na casa do topo. `?casa=` vazio continua sendo "As duas casas", e as setas de dia dos Lembretes passaram a levar `casa=` mesmo vazio, para não voltar para a casa do topo.
- **Mesas** (`mesas.php`): só as mesas da casa escolhida (mesa antiga sem casa conta como da casa padrão). Com "Todos", as duas. O subtítulo mostra a casa.
- **Histórico** (`historico.php`): alterações da casa escolhida e as que não são de nenhuma casa (funcionários, tipos de reserva). O histórico de um registro só (`?registro=`) mostra tudo. O resumo acima da lista diz o filtro.
- Os números do CRM agora batem com o Dashboard: os dois contam reservas com status "Reservado" da mesma casa.

### Trocar de aba sem fechar a conversa
As abas (Todas, Aguardando, Não lidas, Abertas, Minhas, Encerradas), os filtros de canal e etiqueta e a busca agora mantêm a conversa aberta (`c=` vai junto no link e num campo escondido do formulário). A conversa continua aberta mesmo que não apareça na lista da aba escolhida.

### Reservas sem confirmação no painel do dia
Embaixo dos cartões aparece a lista **"Reservas sem confirmação"**: reservas "Reservado" e não confirmadas de hoje, amanhã e depois de amanhã (no máximo 40), da casa escolhida, separadas por dia. As de hoje somem uma hora depois do horário. Cada linha mostra hora, nome, pessoas, tipo, a casa (com "Todos") e o selo "lembrete enviado" quando o CRM já mandou lembrete. O botão:
- **Abrir conversa**, quando já existe conversa de WhatsApp com aquele telefone;
- **Conversar**, quando não existe: usa o `crm.php?abrir_reserva=<id>` que já existia e abre a "Nova conversa" preenchida (pelas regras da Meta, o primeiro contato é por modelo aprovado);
- "sem telefone válido", quando o telefone da reserva não serve para o WhatsApp.
Funções: `crmReservasAConfirmar()` em `crm.php`.

### Respostas rápidas e etiquetas sugeridas
- As sugestões ficaram em `lib/Crm.php` (`CRM_RESPOSTAS_SUGERIDAS` e `CRM_ETIQUETAS_SUGERIDAS`) e a função `crmAdicionarSugestoes()` grava sem trocar as que já existem.
- **Banco versão 4:** no primeiro acesso depois de subir os arquivos, se a tabela de respostas rápidas estiver vazia ela recebe as 8 sugeridas (/ola, /reserva, /confirmada, /aguarde, /evento, /cancelar, /aniversario, /obrigado), e se a de etiquetas estiver vazia recebe as 6 (Evento, Orçamento, Aniversário, Grupo grande, Reclamação, Fornecedor). Isso roda uma vez só: se depois alguém apagar todas, elas não voltam sozinhas.
- Em CRM: configurações há os botões "Adicionar respostas sugeridas" e o novo "Adicionar etiquetas sugeridas", para repor as que faltarem.
- Os textos não citam endereço, horário nem preço, para não inventar informação da casa. Ajuste ou crie respostas com esses dados em Configurações.

### Campanha: só os campos do público escolhido
O `crm-envios.js` já escondia os campos dos outros públicos com o atributo `hidden`, mas o CSS `.crm-campo { display: flex }` vencia o `hidden` e tudo aparecia junto. Agora `.crm-campo[hidden]` e `.crm-check[hidden]` ficam escondidos, e o PHP já manda os campos escondidos, sem piscar ao abrir a página.

### Telefone de exemplo
Os campos de telefone do CRM (Nova conversa, cadastro de cliente na ficha e simulador em Configurações) mostram "(31) 9XXXX-XXXX" em vez de um número que parecia real.

### Testes (01/12/2026)
Banco MariaDB temporário (XAMPP, porta separada) e `php -S` local, com reservas e clientes das duas casas, entrando como desenvolvedor no navegador:
- Pampulha: 1 reserva hoje, 1 de amanhã a confirmar, só a aniversariante da Pampulha; a lista mostrou só reservas da Pampulha, sem a já confirmada, e "sem telefone válido" para o telefone "123". Todos: 2 reservas hoje, 2 aniversariantes, casa em cada linha, e "Abrir conversa" para quem já tinha conversa.
- Com a conversa aberta, clicar em "Encerradas" e trocar o canal para Instagram manteve a conversa aberta.
- Campanha: cada público mostrou só os campos dele, e a casa veio da escolha do topo. Lembretes com "As duas casas" manteve a escolha na seta de próximo dia.
- Mesas no Casarão mostrou só as mesas do Casarão. Histórico na Pampulha mostrou a alteração da Pampulha e a de funcionário, e escondeu a do Casarão.
- As 8 respostas e as 6 etiquetas entraram sozinhas no primeiro acesso (banco versão 4); o botão de etiquetas sugeridas respondeu "0 adicionadas" sem duplicar.
- Nenhum erro de PHP no servidor local. Não foi testado na Hostinger.

### Arquivos alterados
`crm.php`, `crm-envios.php`, `crm-configuracoes.php`, `historico.php`, `mesas.php`, `lib/Crm.php`, `style.css` e, só pela versão nova do CSS (`20261201-14`): `area-reservas.php`, `clientes.php`, `dashboard.php`, `funcionarios.php`, `logs.php`, `painel-reservas.php`, `tipos-reserva.php` e `trocar-senha.php`. O banco se atualiza sozinho (versão 4 do CRM, só preenche sugestões).

## 📊 CRM 01/12/2026: relatórios de atendimento e vendas

Nova tela **CRM > Relatórios** (`crm-relatorios.php`, só o desenvolvedor, como o resto do CRM). Tudo é calculado a partir das mensagens já gravadas, sem tabela de resumo. As conversas de antes desta mudança também entram.

### Filtros
- **Período:** hoje, ontem, últimos 7 dias, últimos 30 dias, este mês, mês passado ou datas escolhidas (até 400 dias).
- **Canal** (WhatsApp, Messenger, Instagram) e **atendente**. Clicar num nome da tabela "Por atendente" também filtra por essa pessoa.
- A **casa escolhida no topo** vale para as vendas e para as reservas. As conversas continuam sendo das duas casas.
- Cada cartão mostra a **variação contra o período anterior** do mesmo tamanho. Verde quer dizer que melhorou: para tempo de resposta, cair é bom.

### O que a tela mostra
- **Volume:** mensagens recebidas (quantas fora do horário e quantas com foto, áudio ou arquivo), respostas da equipe (média por dia, quantas automáticas e quantas em envios em lote), contatos que escreveram (quantos novos), contatos atendidos, atendimentos e atendimentos sem resposta.
- **Tempo de atendimento:**
  - 1ª resposta média e mediana;
  - demora média para responder;
  - % de respostas em até 15 min e em até 5 min;
  - conversas encerradas.
- **Vendas:**
  - vendas fechadas, valor vendido e ticket médio;
  - conversão (vendas ÷ contatos atendidos);
  - vendas perdidas, com o motivo mais comum;
  - reservas de quem conversou;
  - custo estimado da Meta no período.
- **Gráfico por dia:** recebidas e respostas, com um ponto verde nos dias com venda. Passando o mouse aparecem os números do dia.
- **Esperando resposta agora:** as conversas paradas há mais tempo, com link para cada uma.
- **Por atendente:**
  - mensagens, conversas e atendimentos (como atendente principal);
  - 1ª resposta e demora média (com a mediana);
  - % em até 15 min;
  - **tempo ativo**, **duração média do atendimento** e encerradas;
  - vendas, valor, conversão e perdidas.
  - Inclui a linha "Fora do CRM (celular / caixa da Meta)" para respostas dadas fora do sistema.
- **Horários de pico:** mapa de calor das mensagens recebidas por dia da semana × hora, com os 3 horários de mais movimento (bom para montar a escala). Embaixo, a demora média pela hora em que o cliente escreveu, com barra vermelha quando passa de 15 min.
- **Por canal:** vendas por tipo, por casa e motivos das perdas.
- **Vendas e perdas do período:** lista com link para a ficha da conversa.
- **Tabela por dia** e **"Como os números são calculados"**, ambas recolhidas.
- **Exportar** em CSV (separado por `;`, abre direto no Excel): por atendente, por dia, atendimentos (um por linha) e vendas/perdas. Texto que começa com `= + - @` ganha um apóstrofo na frente para o Excel não executar fórmula. Cada exportação fica registrada no log de auditoria.
- **Imprimir:** a versão impressa esconde o menu e os botões.

### Regras do cálculo (`lib/CrmRelatorios.php`)
- **Resposta:** mensagem enviada por uma pessoa, pelo CRM ou pelo celular/caixa da Meta. Não contam as automáticas, os envios em lote (lembrete, parabéns, campanha, identificados por `crm_envios.mensagem_id`) e as que falharam.
- **Demora:** vai da primeira mensagem do cliente ainda sem resposta até a resposta seguinte. O número principal conta **só o horário de atendimento** (CRM > Configurações), pela função `crmSegundosUteis()`. Por exemplo, quem escreve às 3h e recebe resposta às 11h05, com a casa abrindo às 11h, esperou 5 min. "Corrida" é o tempo de relógio.
- **Atendimento:** começa quando o cliente escreve pela primeira vez ou depois de 12 h sem mensagem na conversa. O atendente principal é quem mais respondeu nele.
- **Tempo ativo:** soma dos trechos de mensagens e notas da pessoa com menos de 10 min entre si. Cada trecho conta pelo menos 1 min. É uma estimativa.
- **Reservas de quem conversou:** reservas criadas no período, em qualquer tela, por um telefone que escreveu ao CRM nos 7 dias anteriores.
- O relatório lê também os 7 dias antes do período, só para achar a espera que já estava aberta no começo dele.

### Registro de vendas na ficha da conversa
- Novo bloco **"Resultado da conversa"** na ficha, antes das Etiquetas:
  - **Registrar venda fechada:** tipo (Reserva, Evento/confraternização, Orçamento aprovado, Outra venda), valor (aceita `1.250,50`), pessoas, casa e descrição.
  - **Marcar como perdida:** motivo (Preço, Sem vaga na data, Cliente parou de responder, Desistiu, Foi para outro lugar, Outro) e observação.
  - Cada resultado tem a lixeira para apagar.
  - Registrar ou apagar deixa um aviso na conversa.
- **A reserva criada pelo CRM vira venda sozinha** (`crmVendaDaReserva`, uma vez por reserva):
  - o valor que conta é o da reserva, quando preenchido;
  - se a reserva for cancelada ou apagada depois, a venda aparece riscada e sai da conta.
- **Assumir, Encerrar e Reabrir** agora ficam registrados em `crm_atividades`. Antes eram só um aviso de texto. Por isso as colunas "encerradas" e "assumidas" só contam a partir de 01/12/2026.
- No painel do CRM (sem conversa aberta) há um cartão novo, **"respostas hoje"**, com os contatos atendidos e a 1ª resposta média do dia, que leva aos relatórios.

### Banco (versão 5 do CRM, criada sozinha no primeiro acesso)
- `crm_vendas`: guarda o resultado de cada conversa, venda ou perda, com tipo, valor, pessoas, motivo, casa, reserva ligada e quem registrou. A chave única em `reserva_id` impede contar a mesma reserva duas vezes.
- `crm_atividades`: registra quem assumiu, encerrou ou reabriu cada conversa, e quando.
- O `schema.sql` também foi atualizado.

### Testes (01/12/2026)
- Banco MariaDB temporário com 25 conversas, 214 mensagens, 3 atendentes, vendas, perdas e reservas dos últimos 12 dias, aberto no navegador com login de desenvolvedor:
  - a tela abriu sem erro de PHP nem de JavaScript;
  - os totais conferem com os dados (soma das vendas por pessoa = total);
  - o filtro por atendente funcionou;
  - as 4 exportações CSV saíram certas.
- `crmSegundosUteis()`, com o horário de 11h às 23h: das 3h às 11h05 deu 5 min, e das 22h50 às 11h10 do dia seguinte deu 20 min.
- Na ficha, testei venda registrada (valor `1.250,50` gravado como 1250.50), perda com motivo, apagar resultado, Encerrar gravando em `crm_atividades` e reserva criada pelo CRM virando venda automática.
- Celular (390px): sem rolagem para o lado. As tabelas largas rolam dentro do próprio quadro.
- **Não testado** com a Meta de verdade nem no banco da Hostinger.

### Arquivos
- **Novos:** `crm-relatorios.php`, `crm-relatorios.css` e `lib/CrmRelatorios.php`.
- **Alterados:** `crm.php` (bloco Resultado, ações `registrar_venda`/`excluir_venda`, atividades, venda automática da reserva, cartão do painel), `lib/Crm.php` (versão 5 do banco, tabelas novas), `lib/CrmTela.php` (item "Relatórios" no menu do CRM) e `schema.sql`.
- O CSS novo ficou em arquivo próprio, então o `style.css` e as outras páginas não mudaram.

### Correção do gráfico "Mensagens por dia" (01/12/2026)
- **Problema:** o gráfico era um SVG com `preserveAspectRatio="none"`. Ele esticava o desenho inteiro para a largura do cartão, então as datas e os dias da semana saíam deformados (muito largos e achatados) e, com poucos dias no período, as barras ficavam enormes. O texto também dizia "Maior dia: 1 mensagens".
- **Correção:** o gráfico agora é feito em HTML/CSS (`.crm-rel-colunas` / `.crm-rel-dia` em `crm-relatorios.css`). Cada dia é uma coluna flexível, as barras têm no máximo 18px de largura e a altura é a porcentagem do maior dia. Os rótulos são texto normal e não deformam. Ganhou também uma escala à esquerda (0, metade e o máximo) com linhas-guia. O dia sob o mouse fica destacado e o título mostra os números, como antes. "mensagem" fica no singular quando o maior dia tem 1.
- Em períodos longos (90 dias) o gráfico continua com largura mínima e rolagem lateral, e os rótulos aparecem a cada N dias.
- Testado numa página de teste com o trecho real do `crm-relatorios.php` e o CSS de verdade, com 7 dias (só 1 mensagem) e 30 dias com dados aleatórios.
- Arquivos: `crm-relatorios.php` e `crm-relatorios.css` (versão do CSS trocada para `?v=20261201-3`).

## 🧭 CRM 01/12/2026: navegação revista (itens 6 a 12 da revisão)

### Menu de cima
- **CRM fica marcado em todas as telas do CRM** (Conversas, Envios, Relatórios e Ajustes). Antes, em Envios e Configurações nenhum item aparecia como página atual. A regra está em `menu-funcionario.php` (`$itemAtualMenu`): qualquer página `crm-*.php` conta como "CRM".
- **"CRM: configurações" virou "Ajustes do CRM"** e saiu do grupo "Configurações" do menu de cima. Agora só se chega a ela pela barra do próprio CRM (ícone de controles deslizantes), para não ser confundida com as configurações gerais. Os textos que levavam a ela ("em Configurações > Modelos" etc.) também foram trocados.

### Lista de conversas (`crm.php`, `lib/CrmTela.php`, `crm.js`)
- **Abas em grade:** 3 por linha (2 linhas) quando a lista é estreita e as 6 numa linha só quando a lista tem 620px ou mais. As colunas têm a largura do texto, então nenhuma aba é cortada nem fica sozinha numa segunda linha. Usa *container query* (`container-name: crm-lista`): depende da largura da lista, que é ajustável, e não da largura da tela.
- **Contadores em Abertas e Minhas** (cinza, para não competir com os alertas de Aguardando e Não lidas, que são amarelos). Cada número conta o mesmo que a lista da aba mostra. "Minhas" inclui as encerradas que estão com você, como a lista. Os números se atualizam sozinhos com a lista (`crmContadores()` devolve `abertas` e `minhas` também no `?parcial=1`).
- **Conversa aberta fora do filtro:** se você troca de aba e a conversa aberta não entra no filtro, ela continua no centro e aparece no topo da lista, com o fundo cinza e o selo "Aberta agora · fora deste filtro". Sai da lista quando você abre outra conversa ou volta ao Início.
- **Botão "Início"** ao lado de "Nova conversa": volta ao painel do dia (reservas a confirmar, aniversariantes, cartões do dia) sem perder a aba, o canal e a busca. Fica destacado quando o painel está à vista. Atalho: **Alt + I** (também na lista de atalhos, tecla `?`).

### Ajustes do CRM em abas (`crm-configuracoes.php`)
- As seções (Conexão, Automações, Modelos, Custo, Etiquetas, Respostas rápidas e Simulador) viraram **abas**. Aparece uma seção por vez, e a barra de abas fica presa logo abaixo do menu do topo ao rolar. O script calcula a altura do menu, que muda com a largura da tela.
- A aba é escolhida pelo `#` do endereço, então os avisos depois de salvar voltam para a aba certa, sem mudança no PHP. Um `#` de dentro de uma seção (ex.: `#modelo-12`, depois de salvar as variáveis de um modelo) abre a aba Modelos e rola até o modelo. Sem JavaScript, todas as seções aparecem, como antes.
- **"Salvar automações" sempre visível:** o botão fica numa barra presa no rodapé da tela enquanto o formulário de Automações está à vista. Ao mudar qualquer campo, aparece "Alterações não salvas". Trocar de aba ou sair da página com alterações pendentes pede confirmação.

### Selo "Desenvolvedor" e aviso de modo de teste
- Agora só aparecem para o administrador do sistema (`crmVerAvisosTecnicos()` em `lib/Crm.php`, que hoje é o mesmo que `ehDesenvolvedorAutorizado()`). Isso vale para Conversas, Envios, Relatórios e Ajustes do CRM. Enquanto o CRM for só do desenvolvedor, nada muda na tela. Quando a equipe ganhar acesso, ela não verá esses avisos técnicos.

### Testes (01/12/2026)
- Os testes rodaram num banco MariaDB temporário com 25 conversas (3 encerradas, 5 com o desenvolvedor), num servidor PHP local e no navegador, logado como desenvolvedor.
- **Abas:** medi listas de 240, 260, 300, 340, 600, 620 e 640px e nenhuma aba ficou cortada. Com 620px ou mais, as 6 ficam numa linha só; abaixo disso, ficam em 3×2. No celular (390px) também não houve corte.
- **Contadores:** os números da página e os do `?parcial=1` bateram com a lista (Abertas 22, Minhas 5).
- **Conversa fora do filtro e Início:** a conversa encerrada aberta na aba Abertas apareceu no topo da lista com o selo. Alt+I voltou ao painel mantendo a aba.
- **Menu de cima:** "CRM" ficou marcado em Envios, Relatórios e Ajustes. Mesas continua marcando "Configurações", que não tem mais o item do CRM.
- **Ajustes do CRM:**
  - abrir com `#automacoes` mostra só essa seção, no topo da página;
  - a aba Etiquetas troca a seção e o `#`;
  - a barra de abas fica a 8px abaixo do menu;
  - a barra de Salvar fica presa no rodapé, com o aviso de alterações não salvas;
  - trocar de aba e sair da página com alteração pendente pediram confirmação.
- Não houve erro de PHP no log do servidor nem erro de JavaScript no console.

### Arquivos
- **Alterados:** `crm.php`, `crm.js`, `crm-configuracoes.php`, `crm-envios.php`, `crm-relatorios.php`, `menu-funcionario.php`, `lib/Crm.php`, `lib/CrmTela.php`, `style.css`. Também mudaram só comentários: `crm-cron.php` e `lib/CrmAutomacao.php`.
- **Versão nova do CSS** (`style.css?v=20261201-15`) em todas as páginas que o usam: `area-reservas.php`, `clientes.php`, `dashboard.php`, `funcionarios.php`, `historico.php`, `logs.php`, `mesas.php`, `painel-reservas.php`, `tipos-reserva.php` e `trocar-senha.php`, além das telas do CRM. O `crm.js` foi para `v=20261201-5`.
- Sem mudança no banco.

## 🔁 CRM 01/12/2026: transferir conversa, responder citando, aviso com o CRM fechado e uso no celular

### Transferir a conversa
- Botão **Transferir** (ícone ⇄) no topo da conversa. Abre um painel com **Para quem** (todos os funcionários ativos) e um **Recado** opcional.
- O recado vira **nota interna** ("Para Ana: ..."). Na conversa aparece "Fulano transferiu a conversa para Ana".
- **Ninguém (devolver para a fila)** tira o responsável. Escolher a si mesmo equivale a "Assumir".
- Enquanto o CRM for só do desenvolvedor, os outros funcionários aparecem como "sem acesso ao CRM ainda". Dá para transferir, mas a mensagem avisa que a pessoa ainda não entra no CRM.
- Quem recebe ganha um **aviso no celular/computador** (veja abaixo), se tiver ligado o sino.
- Registro: atividade `transferiu` em `crm_atividades` e `crm_conversa_transferida` no log de auditoria (só ids).

### Responder citando uma mensagem
- Passe o mouse no balão e clique na **seta ↩** (ao lado do rostinho de reagir). No celular, **arraste o balão para a direita**, como no WhatsApp.
- Uma barra "Respondendo a..." aparece acima do campo. O **×** ou **Esc** cancelam.
- Vale para texto, foto, áudio, vídeo e documento. O balão enviado mostra a mensagem citada. Clicar na citação rola até a original e a destaca.
- **Para a Meta:**
  - WhatsApp: `context.message_id` (o cliente vê a citação no app);
  - Instagram: `reply_to.mid` (documentado pela Meta);
  - Messenger: o CRM manda `reply_to` e, se a Página recusar (HTTP 400), reenvia sem a citação, para a resposta não se perder. Arquivo pelo Messenger sai sem citação (o envio multipart não leva citação); ela fica só no CRM;
  - mensagem simulada ou que falhou não tem id da Meta: a citação fica só no CRM.
- **Quando o cliente responde citando**, o CRM liga a resposta à mensagem original. No WhatsApp usa `messages[].context.id`; no Messenger e no Instagram, `message.reply_to.mid`.
- Banco: coluna nova `crm_mensagens.resposta_a_id`.

### Aviso com o CRM fechado (Web Push)
- Basta ligar o **sino (Avisos)** do CRM. Além do som e da notificação com o CRM aberto, ele inscreve o navegador para receber aviso **com a aba ou o app fechado**. Desligar o sino cancela a inscrição.
- **Avisa quando:** chega mensagem nova do cliente e quando uma conversa é transferida para você. Tocar no aviso abre a conversa.
- **Quem recebe:** o responsável pela conversa. Se a conversa não tem responsável, todos que ligaram o sino.
- Com o CRM aberto e em foco, a própria tela avisa e o service worker não repete. Mensagem que chega com mais de 6 h de atraso não gera aviso.
- **iPhone:** só funciona com o sistema instalado na Tela de Início (iOS 16.4 ou mais novo). No Safari comum, o sino avisa só com o CRM aberto e explica como instalar.
- **Ajustes do CRM > Avisos:** lista os seus aparelhos com aviso ligado (navegador, data e último aviso), com **Remover** e **Enviar aviso de teste**.
- **Como funciona:**
  - `lib/CrmPush.php` implementa o padrão Web Push sem biblioteca externa: VAPID (RFC 8292, assinatura ES256) e conteúdo cifrado (RFC 8291, aes128gcm), só com o `openssl` e o `curl` do PHP;
  - o par de chaves do site é criado sozinho no primeiro uso e fica em `crm_ajustes` (`push_vapid_privada` e `push_vapid_publica`). O "assunto" VAPID é o endereço do site, guardado na inscrição (`push_assunto`);
  - as inscrições ficam em `crm_push`. Só são aceitos endereços dos serviços de push conhecidos (Google FCM, Mozilla, Apple e Windows), porque o servidor faz POST nesse endereço. Inscrição recusada com 404 ou 410 é apagada, e também depois de 5 falhas seguidas;
  - o texto vai cifrado: o serviço de push do Google ou da Apple não lê o conteúdo;
  - o webhook chama o aviso depois de responder à Meta. Qualquer erro no aviso vai só para o log e nunca derruba o webhook;
  - `crm-push.php` (só desenvolvedor, com CSRF) atende `?acao=chave`, `inscrever`, `cancelar`, `testar` e `remover`;
  - o `service-worker.js` (versão `v3`) ganhou os eventos `push` e `notificationclick`.

### Celular (PWA)
- Com uma conversa aberta (ou a Nova conversa), o CRM ocupa **a tela inteira**, como no WhatsApp. A seta volta para a lista, e a ficha também abre em tela cheia.
- Antes, o topo do site, a barra do CRM e o aviso de modo de teste ocupavam metade da tela, e o campo de mensagem ficava abaixo da dobra, com rolagem dupla.
- Considera a área segura do iPhone (barra de status e cantos) quando o sistema está instalado (`viewport-fit=cover` no `crm.php`).
- O aviso da página (ex.: "Conversa transferida...") vira aviso flutuante no celular, porque a conversa em tela cheia cobre a faixa do topo.
- O painel de emojis, a barra de reações e o visor de fotos ficam por cima da tela cheia. O painel de transferir ocupa a largura da tela.
- Os botões ao lado do balão ficam maiores no toque (34px).
- Correção: o aviso "Nenhum modelo aprovado sincronizado" da Nova conversa quebrava o texto em colunas no celular.

### Testes (01/12/2026)
Banco MariaDB temporário e `php -S` local, entrando como desenvolvedor:
- **Citação:**
  - no computador, responder citando mostrou a barra, enviou, limpou a barra e desenhou a citação no balão;
  - no modo celular (390×844, com toque), arrastar o balão para a direita abriu a citação certa;
  - um webhook simulado do WhatsApp com `context.id` ligou a resposta do cliente à mensagem original;
  - o `context.message_id` sai no corpo do envio.
- **Transferência:** para "Ana Souza" com recado, gerou a mensagem de sistema, a nota interna "Para Ana Souza: ..." e o aviso de que ela ainda não tem acesso.
- **Web Push:**
  - a biblioteca de referência `http_ece` (Node) decifrou certo, com acento e emoji, o que o PHP cifrou;
  - o `crypto.verify` do Node validou a assinatura VAPID (200 de 200 assinaturas geradas);
  - no serviço real do Google, uma assinatura falsa recebe 403 e a do CRM passa da autenticação. O endereço inventado do teste recebeu 410 e foi apagado sozinho;
  - **não deu para ver a notificação chegando de verdade:** o navegador automático bloqueia notificações, e o Chrome e o Edge com perfil temporário não completaram a inscrição no serviço de push. O primeiro teste real é o botão "Enviar aviso de teste" depois de subir para a Hostinger.
- **Celular:** sem rolagem para o lado em Conversas, conversa aberta, Envios, Relatórios e Ajustes. A conversa, a ficha, a Nova conversa e o painel de emojis ocuparam a tela toda. Não foi testado num aparelho de verdade.
- Nenhum erro de PHP no servidor local. No console, só o aviso esperado de que o navegador automático não tem push.

### Arquivos
- **Novos:** `crm-push.php` e `lib/CrmPush.php`.
- **Alterados:** `crm.php`, `crm.js`, `crm-midia.js`, `crm-configuracoes.php`, `service-worker.js`, `style.css`, `lib/Crm.php`, `lib/CrmTela.php`, `lib/CrmMidia.php` e `lib/MetaApi.php`.
- **Versão nova do CSS** (`style.css?v=20261201-16`) em todas as páginas que o usam: `area-reservas.php`, `clientes.php`, `dashboard.php`, `funcionarios.php`, `historico.php`, `logs.php`, `mesas.php`, `painel-reservas.php`, `tipos-reserva.php`, `trocar-senha.php` e as telas do CRM. O `crm.js` foi para `v=20261201-6` e o `crm-midia.js` para `v=20261201-4`.
- **Banco:** versão **6** do CRM. Atualiza sozinho no primeiro acesso (coluna `resposta_a_id` e tabela `crm_push`).
- **Na Hostinger:** precisa de HTTPS (já tem) e das extensões `openssl` e `curl` do PHP, que o CRM já usa.

---

## 🚀 CRM 01/12/2026: funil de eventos, pesquisa de satisfação, quem sumiu, menu com botões, mensagens agendadas, limpeza de clientes e sugestões por IA

### 1. Funil de eventos e orçamentos (`crm-funil.php`, `lib/CrmFunil.php`)
- Nova tela **CRM > Funil** para acompanhar aniversários, confraternizações, casamentos e eventos de empresa em 5 etapas: **Novo contato → Orçamento enviado → Negociando → Fechado / Perdido**.
- Cada orçamento guarda cliente/empresa, telefone, casa, tipo de evento, valor estimado, data do evento, número de pessoas, responsável, observações e **lembrete de retorno** (data e nota, ex.: *"ligar de volta dia 10"*).
- **Retornos:** orçamentos com retorno para hoje ou atrasado aparecem no topo do Funil (com botões **Feito** e **+3 dias**), num cartão do Painel do dia (`crm.php`) e geram **aviso push** no celular/computador pelo cron (`funil_aviso` e `funil_aviso_hora` em Ajustes do CRM).
- **Integração com Relatórios e Ficha:** mover um orçamento para **Fechado** ou **Perdido** (exigindo motivo da perda) registra o resultado em `crm_vendas` (entra em `crm-relatorios.php`, inclusive para orçamentos criados sem conversa); reabrir ou excluir remove o resultado. A ficha da conversa ganhou o bloco **"Eventos e orçamentos"** para criar e acompanhar orçamentos sem sair do chat.

### 2. Pesquisa de satisfação depois da visita (`lib/CrmPesquisa.php`, `crm-envios.php?aba=pesquisa`)
- Envio manual (aba **Envios > Pesquisa de satisfação**) ou automático pelo cron no dia seguinte à reserva (`auto_pesquisa`, desligado por padrão; entra apenas quem teve status `Reservado` e não faltou).
- Usa um modelo aprovado do WhatsApp com botões de resposta rápida (ex.: `pesquisa_satisfacao` — *"Olá, {{1}}! Obrigado pela visita à {{2}}. Como foi sua experiência com a gente?"*, botões: **Ótimo**, **Bom**, **Precisa melhorar**).
- **Nota alta (4 ou 5):** responde agradecendo e envia o link de avaliação do Google da unidade da reserva (`pesquisa_link_pampulha` e `pesquisa_link_casarao` em Ajustes do CRM).
- **Nota baixa (1 a 3):** pede desculpas e pergunta o que aconteceu, abre um **alerta para o gerente** (push + destaque no painel do dia e em Envios > Pesquisa) e guarda a mensagem seguinte do cliente como comentário da pesquisa. O gerente pode registrar o que foi feito e marcar o alerta como **tratado**.
- O resumo de satisfação (média, respostas e alertas abertos) também aparece em **CRM > Relatórios**.

### 3. Recuperar quem sumiu (`crm-envios.php?aba=retorno`, `lib/CrmEnvios.php`)
- Nova aba **Envios > Quem sumiu** com público pronto de clientes sem reserva há mais de **90 dias** (valor padrão configurável em Ajustes do CRM > Automações e ajustável na tela; opção para incluir quem nunca reservou).
- Mostra última visita, há quantos dias o cliente não reserva e total de reservas anteriores, respeitando a casa escolhida no topo. Quem já recebeu campanha de retorno nos últimos 60 dias aparece avisado e desmarcado por padrão.
- Modelo sugerido para criar na Meta: `saudade_retorno` (categoria Marketing, botão *"Quero reservar"*).

### 4. Botões e menu interativo (`lib/CrmMenu.php`, `lib/MetaApi.php`, `crm-configuracoes.php#menu`)
- Padrão pronto com 4 opções: **Fazer reserva**, **Ver cardápio**, **Endereço** e **Falar com atendente** (editáveis em **Ajustes do CRM > Menu com botões**).
- **Envio na Meta:** no WhatsApp, até 3 opções saem como botões diretos (`interactive` tipo `button`) e 4 a 10 opções saem como menu em lista (`interactive` tipo `list`, respeitando o limite da Cloud API); no Messenger e no Instagram, saem como `quick_replies`.
- **Uso manual e automático:** pode ser enviado direto da conversa (botão **Menu / Botões**, usando o menu padrão ou montando opções avulsas na hora) ou automaticamente como boas-vindas (desligado por padrão, no máximo 1 vez a cada 12 h dentro do horário de atendimento). Quando o cliente toca numa opção (`crm:menu:<chave>`), o webhook envia a resposta configurada (e destaca pedido de atendimento humano quando marcado).
- No modo de teste, clicar nos botões do balão simula o toque do cliente pelo mesmo caminho do webhook.

### 5. Mensagem agendada para uma conversa específica (`lib/CrmAgendadas.php`, `crm.php`)
- Botão **Agendar envio** abaixo do compositor da conversa, com atalhos rápidos (*+2 horas*, *Amanhã 10h*, *Amanhã 14h*) ou data/hora livre (até 180 dias).
- Aceita texto livre (avisando quando o horário cair fora do prazo de 24 h) ou modelo aprovado no WhatsApp (recomendado para depois das 24 h), além da opção **"Cancelar sozinho se o cliente escrever antes desse horário"**.
- Agendamentos pendentes e falhas recentes ficam visíveis numa barra acima do compositor com botão **Cancelar**. O envio no horário é feito pelo cron (`crm-cron.php`).

### 6. Juntar clientes duplicados e corrigir nome = telefone (`clientes-duplicados.php`, `lib/CrmClientes.php`)
- Nova tela **Limpar duplicados** acessível por botão em **Clientes** (nível Gerente ou superior) e por link em Ajustes do CRM.
- **Telefones duplicados:** agrupa clientes pela mesma chave normalizada (DDD + 8 últimos dígitos, pegando diferenças de pontuação, DDI 55 e 9º dígito). Ao juntar (dentro de transação SQL), mantém o cadastro principal com o melhor nome e data de nascimento, transfere conversas do CRM, orçamentos do funil e envios, padroniza o telefone das reservas e grava tudo no histórico. Permite marcar grupos como *"não são a mesma pessoa"* para ignorar.
- **Nome que é telefone:** lista clientes cadastrados com número no lugar do nome (ex.: `"31 994504084"`) e sugere automaticamente o nome real achado nas conversas do CRM ou nas reservas com o mesmo telefone.

### 7. Respostas sugeridas por IA (`lib/CrmIa.php`, `crm-configuracoes.php#ia`, `crm.php`, `crm.js`)
- Recurso **opcional e pago por uso** (desligado por padrão). A chave `ANTHROPIC_API_KEY` (e opcionalmente `CRM_IA_MODELO`, padrão `claude-haiku-5-5`) fica apenas no `config.php` fora da `public_html`, nunca no banco nem no GitHub.
- Em **Ajustes do CRM > IA**, é possível ligar/desligar, definir o limite diário de pedidos (`ia_limite_dia`), cadastrar o cardápio/preços/horários/endereços das casas (`ia_informacoes`) e acompanhar o uso de tokens no dia e no mês (`crm_ia_usos`).
- Quando ligada, o botão **Sugerir com IA** aparece na conversa e gera 3 sugestões curtas baseadas nas últimas 12 mensagens, nos dados de reserva/orçamento do cliente e no cardápio cadastrado. A IA **nunca envia mensagem sozinha**: clicar numa sugestão preenche o campo de texto para o atendente revisar e enviar.

### Banco (versão 7 do CRM — atualiza sozinho no primeiro acesso)
- Novas tabelas: `crm_oportunidades`, `crm_pesquisas`, `crm_agendadas` e `crm_ia_usos`.
- Coluna nova `crm_conversas.menu_em` e `crm_vendas.conversa_id` passando a aceitar `NULL` (vendas fechadas pelo funil sem conversa vinculada). `schema.sql` atualizado.

### Testes (01/12/2026)
- Sintaxe verificada com `php -l` em todos os arquivos `.php` (0 erros) e `node --check` em `crm.js` e `crm-envios.js` (0 erros).
- Bateria automatizada em MariaDB temporário isolado (UTF-8mb4) + servidor PHP local + simulador HTTP local da API da Anthropic (42 verificações funcionais + 10 telas HTTP logado como desenvolvedor + 3 endpoints AJAX + `crm-cron.php` via CLI):
  - **Funil:** criação, retorno atrasado, movimentação entre todas as etapas, registro e remoção em `crm_vendas` sem conversa, exibição nos relatórios e recusa de "Perdido" sem motivo;
  - **Pesquisa:** elegibilidade excluindo faltas, criação e processamento de lote, clique em nota alta via webhook enviando link do Google da Pampulha, clique em nota baixa gerando alerta + captura do comentário seguinte via webhook + marcação como tratado;
  - **Quem sumiu:** filtro de 90 dias com e sem "incluir quem nunca reservou";
  - **Menu com botões:** envio do menu padrão (4 opções com payloads `crm:menu:*`) e resposta automática ao toque;
  - **Mensagens agendadas:** rejeição de horário passado, envio pelo cron quando vence e cancelamento automático quando o cliente responde antes;
  - **Clientes duplicados:** detecção com/sem 9º dígito, detecção de nome=telefone com sugestão da conversa, mesclagem em transação transferindo conversa e padronizando telefone da reserva;
  - **IA:** geração de 3 sugestões via mock HTTP da Anthropic, contabilização de tokens em `crm_ia_usos` e chamada AJAX `acao=sugerir_ia`;
  - **Telas HTTP:** `crm.php`, `crm.php?c=1`, `crm-funil.php`, `crm-funil.php?novo=1`, `crm-envios.php?aba=pesquisa`, `crm-envios.php?aba=retorno`, `crm-relatorios.php`, `crm-configuracoes.php`, `clientes.php` e `clientes-duplicados.php` responderam HTTP 200 sem erros, warnings ou notices de PHP.
- **Não testado:** chamadas reais à API da Meta e à API paga da Anthropic (faltam conta/chaves reais em produção).

### Arquivos
- **Novos:** `crm-funil.php`, `clientes-duplicados.php`, `lib/CrmFunil.php`, `lib/CrmPesquisa.php`, `lib/CrmMenu.php`, `lib/CrmAgendadas.php`, `lib/CrmClientes.php` e `lib/CrmIa.php`.
- **Alterados:** `crm.php`, `crm.js`, `crm-envios.php`, `crm-relatorios.php`, `crm-configuracoes.php`, `clientes.php`, `style.css`, `schema.sql`, `config.example.php`, `lib/Crm.php`, `lib/CrmAutomacao.php`, `lib/CrmEnvios.php`, `lib/CrmRelatorios.php`, `lib/CrmReservas.php`, `lib/CrmTela.php` e `lib/MetaApi.php`.
- **Versão nova do CSS** (`style.css?v=20261201-17`) em todas as páginas que o usam (`area-reservas.php`, `clientes.php`, `dashboard.php`, `funcionarios.php`, `historico.php`, `logs.php`, `mesas.php`, `painel-reservas.php`, `tipos-reserva.php`, `trocar-senha.php` e telas do CRM). `crm.js` atualizado para `v=20261201-7`.

### Revisão das 7 funções (01/12/2026)
Conferência do commit `6b3f972` refeita do zero, num MariaDB temporário com conversas, clientes e reservas de teste, além de servidor PHP local logado como desenvolvedor.
- **Corrigido, pesquisa de satisfação:** respostas digitadas como "Não gostei" ou "Não foi bom" eram lidas como nota alta, porque contêm "gostei" e "bom". Agora as negativas são conferidas primeiro e viram alerta para o gerente (`crmClassificarPesquisa` em `lib/CrmPesquisa.php`). Os botões do modelo ("Ótimo", "Bom", "Precisa melhorar") já funcionavam.
- **Atualizado, IA:** o modelo padrão passou a ser `claude-haiku-5-5` (`lib/CrmIa.php`, `config.example.php`). Para usar outro, preencha `$CRM_IA_MODELO` no `config.php`.
- **Conferido e funcionando:**
  - funil: criar, valor "3.500,00", retorno de hoje, fechar (cria a venda), reabrir (remove a venda), perder e excluir;
  - pesquisa: público do dia anterior, nota baixa com alerta, comentário capturado e alerta tratado;
  - quem sumiu (90 dias), menu padrão e toque em "Falar com atendente";
  - mensagem agendada: o cron envia e um horário no passado é recusado;
  - duplicados: um grupo de 3 cadastros com e sem 9º dígito e DDI foi juntado, e o nome que é telefone foi detectado;
  - cron completo (`crmRodarAutomacoes`).
- **Atualização do banco:** um banco criado com o `schema.sql` da versão anterior (v6), com colação `utf8mb4_unicode_ci`, foi para a v7 sozinho no primeiro acesso. `crm_vendas.conversa_id` passou a aceitar vazio e o funil fechou uma venda sem conversa.
- **Telas:** `crm.php`, conversa aberta, Funil, Envios (pesquisa e quem sumiu), Ajustes do CRM (menu e IA), Relatórios, Clientes, Limpar duplicados e Dashboard abriram com HTTP 200, sem erro de PHP no log. No navegador, o console ficou sem erro de JavaScript no CRM e no Funil.
- Para subir nesta revisão: `lib/CrmPesquisa.php` e `lib/CrmIa.php`.

## 🔀 CRM 01/12/2026: abas só com as conversas delas e duas contas por canal

### Abas da lista (correção)
Antes, a conversa aberta aparecia em **todas** as abas (Todas, Aguardando, Não lidas, Abertas, Minhas e Encerradas), fixada no topo com o aviso "Aberta agora · fora deste filtro" (item 9 da revisão de navegação). Isso parecia um erro: a mesma pessoa aparecia em "Encerradas" mesmo com a conversa aberta.

Agora cada aba lista **só as conversas que pertencem a ela**. A conversa que você estava lendo continua aberta no centro ao trocar de aba (isso não mudou), mas só entra na lista das abas em que ela se encaixa. O aviso "fora deste filtro" e o CSS dele (`.crm-item--fora`, `.crm-selo--fora`) saíram.

### Duas contas de WhatsApp, Messenger e Instagram (`lib/CrmContas.php`)
O CRM aceita uma segunda conta em cada canal: outro número de WhatsApp, outra Página do Facebook (Messenger) e outro Instagram. Tudo cai na mesma caixa de conversas, e **cada conversa responde pela conta que recebeu**.

**Como ligar a segunda conta.** No `config.php` (fora da `public_html`), repita as variáveis com `_2` no fim:

| Variável | Para quê |
| --- | --- |
| `WA_PHONE_NUMBER_ID_2` | id do 2º número de WhatsApp |
| `WA_WABA_ID_2` e `WA_ACCESS_TOKEN_2` | só se o 2º número estiver em outra conta do WhatsApp Business. Vazios = usam os da conta 1 |
| `META_PAGE_ID_2` e `META_PAGE_TOKEN_2` | 2ª Página do Facebook (Messenger) |
| `META_IG_ID_2` | 2º Instagram profissional. Ele precisa da Página 2, porque responde pelo token dela |
| `WA_NOME`, `WA_NOME_2`, `META_PAGE_NOME`, `META_PAGE_NOME_2`, `META_IG_NOME`, `META_IG_NOME_2` | nomes que aparecem no CRM (ex.: "Pampulha" e "Casarão"). Vazios = "WhatsApp 1", "WhatsApp 2"... |

O `config.example.php` já traz essas linhas. O **webhook é o mesmo**: na Meta, ligue o 2º número, a 2ª Página e o 2º Instagram ao mesmo app, com a mesma URL e os mesmos campos. Em **Ajustes do CRM > Conexão** aparecem a situação das variáveis da conta 2 e os botões "Testar conexão" e "Assinar eventos da Página" de cada conta. Mensagem de um número, Página ou Instagram que não está no `config.php` continua sendo ignorada.

**No dia a dia:**
- Na lista e no topo da conversa aparece um selo com o nome da conta (só quando o canal tem duas contas).
- O filtro de canal ganhou as contas: "WhatsApp (todas as contas)", "· Pampulha", "· Casarão"...
- **Nova conversa:** com dois números de WhatsApp aparece "Enviar pelo número".
- Envio em lote, lembretes, aniversários, pesquisa e retorno usam a conversa mais recente da pessoa, em qualquer número. Quem nunca falou com a casa recebe pelo número 1.
- **Modelos:** "Sincronizar modelos" lê as duas contas do WhatsApp Business, quando são diferentes, e junta a lista. Para um modelo sair pelos dois números, ele precisa existir com o mesmo nome e idioma nas duas contas.
- **Simulador:** com duas contas aparece "Conta que recebe".
- A mesma pessoa pode ter uma conversa com cada número. São conversas separadas, como no celular.

**Como funciona por dentro:**
- A coluna nova `crm_conversas.conta` guarda o id da conta que recebeu: o `phone_number_id`, o id da Página ou o id do Instagram.
- Vazio quer dizer conta 1. Assim, todas as conversas de antes continuam na conta principal sem precisar converter nada.
- A chave única passou de (canal, contato) para (canal, conta, contato).
- Antes de cada envio, download de arquivo ou consulta à Meta de uma conversa, `crmUsarContaDaConversa()` troca os campos `wa_*`, `page_*` e `ig_id` que `crmConfig()` devolve, e `lib/MetaApi.php` passa a falar com aquela conta.
- Os dados brutos do config ficam em `crmConfigBase()`.

**Banco:** versão 8 do CRM. Ele se atualiza sozinho no primeiro acesso: cria a coluna `conta` e troca a chave única. O `schema.sql` também foi atualizado.

### Testes (01/12/2026)
Foram feitos com um banco MariaDB temporário, uma Graph API simulada que registra para qual conta e com qual token cada chamada saiu, e `php -S` local, entrando como desenvolvedor:
- **Recebimento:** mensagens para o número 1, o número 2, a Página 1, a Página 2 e o Instagram 2 criaram 5 conversas, cada uma com a conta certa. Um número e um Instagram que não estão no config foram ignorados.
- **Envio:** cada resposta saiu pela conta da conversa:
  - WhatsApp 2: `/222/messages`, com o token herdado da conta 1;
  - WhatsApp 1: `/111/messages`, logo em seguida, sem "grudar" na conta anterior;
  - Messenger 2 e Instagram 2: `/p2/messages`, com o token da Página 2;
  - Messenger 1: `/p1/messages`.
- **Conversa nova:** quem falou por último com o número 2 continuou nele. Um contato novo nasceu no número 1.
- **Modelos:** a sincronização juntou os modelos das duas contas do WhatsApp Business.
- **Ajustes do CRM:** o "Testar conexão" da conta 2 consultou a Página 2. O simulador com "Conta que recebe = 2" criou a conversa no número 2.
- **Atualização do banco:** um banco na versão 7, com a chave antiga, foi para a 8 sozinho. As conversas antigas ficaram na conta 1, e uma mensagem nova do mesmo contato entrou na mesma conversa.
- **Abas:** com uma conversa aberta e não encerrada:
  - Encerradas mostrou só a conversa encerrada;
  - Minhas mostrou só a conversa com responsável;
  - Abertas, Aguardando e Não lidas mostraram só as conversas certas.
- **Filtro por conta:** "· Casarão" mostrou só a conversa do número 2.
- Nenhum erro de PHP no servidor nem de JavaScript no console. Não foi testado com a Meta de verdade nem na Hostinger.

### Arquivos
- **Novo:** `lib/CrmContas.php`.
- **Alterados:** `crm.php`, `crm-configuracoes.php`, `crm-midia.php`, `lib/Crm.php`, `lib/CrmTela.php`, `lib/CrmMenu.php`, `lib/CrmMidia.php`, `style.css`, `config.example.php` e `schema.sql`.
- **Só pela versão nova do CSS** (`20261201-18`): `area-reservas.php`, `clientes.php`, `clientes-duplicados.php`, `crm-envios.php`, `crm-funil.php`, `crm-relatorios.php`, `dashboard.php`, `funcionarios.php`, `historico.php`, `logs.php`, `mesas.php`, `painel-reservas.php`, `tipos-reserva.php` e `trocar-senha.php`.

## 🎬 Site 10/12/2026: vídeo "Conheça a casa" (vertical, feito para o celular)

Entrou no site (`index.html`) uma seção nova, **"Conheça a casa"** (`#video`). Ela fica entre a Galeria e Eventos e tem o vídeo de apresentação da churrascaria: drone pela avenida, fachada, entrada e salão. O menu do topo ganhou o link **"Vídeo"**.

### Os arquivos do vídeo (`assets/video/`)
O original (`Edit1_Churrascaria.mp4`) tem 136,7 MB: HEVC 1080×1920, 66 s, uns 17 Mbps. Não serve para site, e o GitHub recusa arquivos acima de 100 MB, o que travaria a implantação automática. Por isso **o original não entra no repositório**. Ele foi comprimido em duas versões de 720×1280, a 30 qps e com áudio:

| Arquivo | Formato | Tamanho | Quem usa |
|---|---|---|---|
| `churrascaria-pampulha.webm` | VP9 + Opus 80k | 9,1 MB | Chrome, Edge, Firefox e Android (vem primeiro no `<video>`) |
| `churrascaria-pampulha.mp4` | H.264 High + AAC 96k, `+faststart` | 11,7 MB | iPhone/Safari e qualquer aparelho sem WebM |
| `churrascaria-pampulha-capa.jpg` | JPG 720×1280 | 45 KB | Capa (`poster`), mostrada antes do vídeo carregar (o tapete "Pampulha Churrascaria" na entrada, aos 10 s) |

Comandos usados (ffmpeg 9), para refazer com um vídeo novo:
```bash
# MP4 (universal). A bitrate fica limitada porque o vídeo de drone tem muito movimento: sem o limite, deu 21 MB
ffmpeg -i ORIGINAL.mp4 -vf "scale=720:-2,fps=30" -c:v libx264 -profile:v high -level 4.0 -pix_fmt yuv420p -crf 27 -maxrate 1400k -bufsize 2800k -preset slow -c:a aac -b:a 96k -ac 2 -movflags +faststart assets/video/churrascaria-pampulha.mp4
# WebM (menor)
ffmpeg -i ORIGINAL.mp4 -vf "scale=720:-2,fps=30" -c:v libvpx-vp9 -pix_fmt yuv420p -crf 36 -b:v 1000k -maxrate 1300k -bufsize 2600k -row-mt 1 -tile-columns 2 -deadline good -cpu-used 2 -c:a libopus -b:a 80k assets/video/churrascaria-pampulha.webm
# Capa
ffmpeg -ss 10 -i ORIGINAL.mp4 -frames:v 1 -vf "scale=720:-2" -q:v 5 assets/video/churrascaria-pampulha-capa.jpg
```

### Como aparece
- **Celular:** título e texto em cima, o vídeo logo abaixo e o botão "Fazer uma reserva" embaixo dele. O vídeo ocupa quase toda a largura da tela, até 420 px, e nunca passa de 82% da altura visível (`svh`, com `vh` de reserva), então aparece inteiro sem precisar rolar.
- **Computador:** texto e botão à esquerda, vídeo à direita num quadro vertical de cantos arredondados, com altura `min(78vh, 720px)`.
- Fundo escuro em degradê (o mesmo do cartão de Eventos), para o vídeo se destacar.
- Os botões de **pausar** e de **som** ficam no **topo** do vídeo. Embaixo, o botão flutuante do WhatsApp cobria o do som no celular.
- `scroll-margin-top: 50px`: ao clicar em "Vídeo" no menu, o vídeo não fica escondido sob a barra fixa.

### Como se comporta (`script.js`, `initTourVideo`)
- **Não pesa no carregamento da página:** o `<video>` tem `preload="none"` e os `<source>` usam `data-src`. O download só começa quando a seção chega a 300 px da tela.
- **Toca sozinho, sem som e em loop** (`muted playsinline`, exigência do iPhone) quando pelo menos metade do vídeo está visível. **Pausa** quando sai da tela ou quando a aba fica em segundo plano.
- **Som:** o cliente liga e desliga no botão. Se o navegador recusar voltar a tocar com som, o vídeo tenta de novo mudo.
- Tocar no vídeo pausa ou continua. Se o cliente pausou, o vídeo não volta sozinho ao rolar a página.
- **Sem autoplay** para quem pede menos movimento (`prefers-reduced-motion`), para quem está com economia de dados (`Save-Data`) e para o iPhone em modo de economia de energia (o `play()` é recusado). Nesses casos aparece um botão grande de play sobre a capa, e o vídeo toca com som quando o cliente aperta.
- O service worker não guarda `.mp4`/`.webm` em cache (a regra dele só pega css, js, imagens e fontes). O vídeo vai sempre direto à rede.

### Arquivos
- **Novos:** `assets/video/churrascaria-pampulha.webm`, `assets/video/churrascaria-pampulha.mp4` e `assets/video/churrascaria-pampulha-capa.jpg`.
- **Alterados:** `index.html` (seção `#video`, link no menu e versões `style.css?v=20261210-2` e `script.js?v=20261210-2`), `style.css` (bloco "Vídeo: tour pela casa") e `script.js` (`initTourVideo`).

### Testes (10/12/2026, servidor local, Chromium)
- **Celular (390×844):** o vídeo carregou o WebM (65,97 s) e tocou mudo ao aparecer. O som ligou e desligou, e o rótulo do botão mudou. Ao sair da tela o vídeo pausou, e ao voltar tocou de novo. Depois de uma pausa feita pelo cliente, ele não voltou sozinho.
- **MP4:** tocou no navegador (65,97 s).
- **Computador (1366×800):** pelo link "Vídeo" do menu, o vídeo ficou inteiro abaixo da barra fixa.
- Nenhum erro de JavaScript no console. Só apareceu o 404 do `favicon.ico`, que já existia.
- **Não testado:** um iPhone de verdade. Vale abrir no Safari depois de publicar.

### Publicação
- Commit direto na `main` e push em 10/12/2026. A implantação automática da Hostinger publica o vídeo junto com o site. Ficaram fora do commit, de propósito: o vídeo original de 136 MB, a pasta `.agent-ide/`, `backup-banco.php` e `Logo casarao itau.JPG`.
