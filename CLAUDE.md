# Horários Acadêmicos (antigo SGA)

Aplicação web para o IFTO que gera grades horárias automaticamente. PHP 8.3+ com MVC próprio
(sem Composer/frameworks), **SQLite** (arquivo `database/sga.sqlite`; horas/JSON em `TEXT`),
Bootstrap 5.3 servido localmente (`assets/vendor/`, sem CDN). Horários em tempo real
(`hora_inicio`/`hora_fim` como texto "HH:MM:SS"), sem períodos fixos. Também roda como app
desktop Windows (Electron + PHP embutido + SQLite; ver `desktop/`).

## ⚠️ Regras críticas

- **O banco contém DADOS REAIS** (professores, disciplinas e atribuições do campus).
  NUNCA inserir dados fictícios nem remover registros sem confirmação explícita do usuário.
  Para testar o gerador sem gravar: replicar `gerar()` via Reflection pulando `salvar()` (só SELECTs).
- **mbstring NÃO está instalado**: proibido `mb_*`. Para UTF-8 usar PCRE com flag `/u`
  (ex.: `preg_match('/^.{0,50}/us', ...)` para truncar sem quebrar acentos).
- Toda mudança de schema: escrever uma **migration** incremental em
  `database/migrations/NNN_*.sql` (ALTER/CREATE IF NOT EXISTS, não destrutiva) **e**
  refletir no `database/schema.sql` (usado só para bancos novos). Aplicar com
  `php database/migrate.php` (up). Ver "Migrations" abaixo.

## Estrutura

- `app/Core/` — Router (regex), Database (PDO singleton, prepared statements sempre), View
- `app/Controllers/` — BaseController (`get/post/flash/render`) + controllers; rotas em `routes.php`
- `app/Models/` — BaseModel + Curso, Turma, Disciplina, Professor, Sala, Semestre, Horario
- `app/Services/` — ScheduleGenerator, TimeHelper (min↔TIME), Exporter, FeasibilityChecker,
  GradeLayout (malha de slots — fonte única compartilhada pela view e pelo PDF), PdfExporter
- `lib/fpdf/` — FPDF 1.86 vendorizado (PHP puro, licença permissiva), único uso: PdfExporter
- `config/database.php` — credenciais (env vars com fallback)
- Servidor dev: `php -S 127.0.0.1:8080 -t public`

## Fluxo principal

Curso (turno, intervalos, duração de aula) → Turmas → Disciplinas (`qtd_encontros_semanais`,
`qtd_aulas` por encontro, `qtd_professores`, `semestre_oferta` bitmask) → Professores
(disponibilidade por turno, 2 cores únicas da paleta de 50) → Semestre → Atribuição
(`semestre_atribuicoes` com `slot` para múltiplos professores; duas telas equivalentes —
dropdowns ou quadro drag & drop) → Gerar → Grade.

## ScheduleGenerator (app/Services/ScheduleGenerator.php)

Fases: carregar → criar atividades (1 por encontro; encontros divididos entre slots de
professores) → ordenação MCF (menos dias, maior duração, professor mais carregado) → greedy →
busca local (swap de falhas) → `otimizarTudo()` (`otimizar()` hill climbing alternado com
`otimizarCompostos()`) → `garantirDoisDias()` → `puxarParaInicioDoTurno()` → salvar.

- **Slots**: `slotsAula()` gera a MESMA malha da grade visual (passos de `duracao_aula_minutos`
  pulando intervalos). Encontros podem ATRAVESSAR intervalos (ex.: 6 aulas = 07:00–11:50 com
  break embutido; `hora_fim` inclui o intervalo). `GradeLayout` gera **um bloco por linha de
  horário** (rowspan sempre 1): cada linha repete disciplina, o horário daquela linha e o
  professor — decisão do usuário, para não sobrar vazio entre o nome e a faixa em blocos altos.
- **Falhas** são gravadas no limbo (ver abaixo) e listadas no log da geração.
- **Regra dura (dez/2026): o professor não dá duas disciplinas DIFERENTES na mesma turma no mesmo
  dia** (`professorTemOutraDisciplinaNaTurma()`, checada em `gerarCandidatos()`, logo vale em
  todas as fases). Dois encontros da MESMA disciplina no dia seguem só no soft S3. Consequência
  conhecida: quem tem 3 disciplinas numa turma (ou 2 com uma delas em 2 encontros) precisa de 3+
  dias — em 2027/1, Ana Paula (1º série), Kiahra (3º série) e Osvaldo (1º série). O arrastar e
  soltar da grade NÃO checa esta regra.
- **Posição no dia (dez/2026, regra dura)**: `disciplinas.posicao_dia` (migration 013; select no
  cadastro, selo na listagem) — 0 qualquer, 1 **primeira** aula do dia da turma, 2 **última**
  (caso real: Educação Física do médio por último). `violaPosicaoNoDia()` confere nos DOIS
  sentidos (a própria e as já agendadas), então a ordem de agendamento não importa. "Última" =
  nada da turma começa depois do fim dela naquele dia (pode ser 11:50 num dia sem tarde, ou fim da
  tarde). O dia da Ed. Física fecha a tarde da turma — resolvido pelo despejo (abaixo). Drag &
  drop não checa.
- **`otimizarCompostos()`** (dez/2026, chamado por `otimizarTudo()`): o `otimizar()` move UMA aula por vez e fica preso em dois
  casos reais do 2027/1 — turma sem folga (noturno com 1 disciplina por noite: cada aula só tem um
  lugar, reordenar exige TROCAR duas aulas da turma, às vezes + ajustar outra aula do professor) e
  professor com 2 aulas no dia isolado (mover uma só abre um 3º dia). Movimentos: troca de dia entre
  duas aulas da mesma turma (+ ajuste: mover um dia inteiro de um dos professores) e mover o dia
  inteiro de um professor. Custo comparado = `calcularScore(..., comDias: false)` de cada aula
  afetada (ela fora da grade) **+ `custoDiasProfessor()`** (S7 medido no professor inteiro). Medir
  S7 aula a aula NÃO serve: com 2 aulas no mesmo dia uma "vê" a outra e o dia nunca conta como
  novo — foi o primeiro protótipo, e não resolvia nada. Simulação a seco: 0 professores com dias
  não adjacentes nos dois semestres (antes: 3 em 2027/1, 2 em 2026/2), +95 min de janela de turma
  em 2027/1, ~8 s por geração (o controller faz `set_time_limit(300)`).
  Terceiro movimento, **`tentarReplanejarSemana()`**, só para quem está fora do alvo
  (`professoresForaDoAlvo()`: 3+ dias ou dias separados sem a flag): tira TODAS as aulas do
  professor e testa cada divisão entre dois dias seguidos (2^n × 4 pares, até 6 aulas), ficando
  com a mais barata. Caso real: Rogério só chegava a 2 dias mexendo nas 5 aulas de uma vez. O
  encaixe de várias aulas num dia (`colocarTodosNoDia()`) volta atrás quando o horário escolhido
  para uma bloqueia a seguinte (orçamento de 300 tentativas) — antes um dia "não cabia" cabendo.
  Se não houver divisão melhor, `tentarReplanejarComDespejo()` tira antes UMA aula de outro
  professor numa turma dele (posição fixa primeiro) e a recoloca depois — caso real: a Ed. Física
  "última aula" da 3º série fechava a sexta do Rogério. O replanejamento é o 1º passo de cada
  rodada (antes das trocas, que fechavam a oportunidade), e `otimizarTudo()` alterna simples e
  compostos por até 3 rodadas.
- **"Também assistida por" (dez/2026, regra dura)**: tabela `disciplina_turmas_extra`
  (migration 014; checkboxes no cadastro da disciplina, selo "+ 2º série" na listagem). Caso real:
  progressão parcial do médio — quem reprovou em Matemática I/Física I vai para a 2ª série e
  continua cursando-as na 1ª. A atividade leva `turmas_extra` e `turmasDa()` faz a aula ocupar a
  agenda de TODAS (atribuir/remover/restaurar/custoAfetados/ocupação combinada), então nenhuma
  aula da turma vinculada coincide e o vão aparece sozinho — a "lacuna" manual não é necessária
  (preferência de professor + lacuna não garantia nada). `horarios` grava só a turma própria.
  **Só N encontros** (migration 015, `encontros`; NULL = todos; seletor ao lado da turma marcada):
  o vínculo vai nas N primeiras atividades da disciplina (`turmasExtraDoEncontro()`) — os
  encontros são iguais, então o gerador segue escolhendo QUAL fica livre. Como `horarios` não diz
  qual encontro leva o vínculo, o drag & drop (`progressaoPiora()`, em mover e trocar) conta os
  encontros da disciplina sem aula da turma vinculada antes e depois e só recusa se cair abaixo
  de N E piorar (grade anterior ao vínculo não trava o arrastar). O `FeasibilityChecker` soma
  na turma vinculada só os N encontros.
  **Só em curso com progressão parcial** (`cursos.progressao_parcial`, migration 016, checkbox no
  cadastro do curso, selo na listagem): o campo só aparece na disciplina de curso com a flag e só
  lista turmas do MESMO curso (o controller descarta o resto do POST). Gerador, viabilidade,
  `progressaoPiora()` e o selo da listagem ignoram vínculos de curso sem a flag (JOIN em
  `cursos`) — desligar a flag desativa o vínculo sem apagar o que foi marcado.
  **Vão na turma vinculada (S10, `progressao_meio` 3000 / `progressao_ponta` 800, migration 017)**:
  para quem NÃO está em progressão a aula é um buraco. Na turma vinculada a ocupação leva
  `'extra' => true` (`entradaTurma()`), e `custoVaoProgressao()` cobra, por vão: turno da turma
  inteiro sem aula própria = 0, vão na ponta do turno = ponta, entre aulas próprias = meio (delta
  com−sem a aula, nos dois sentidos). `janela_turma` continua vendo o vão como ocupado. Simulação
  2027/1 (vínculos reais): sem S10 a Mat I caía no meio da manhã da 2ª série; com os padrões os 3
  vãos ficam em turno livre, mesmos professores com 3 dias, mas médio 22→30 aulas à tarde (para o
  turno da 2ª ficar livre, a Mat I vai à tarde da 1ª). Pesos menores (1500/300, 3000/200) deixam o
  vão na ponta e a tarde em 26–28. 2026/2 idêntico com e sem S10.
  **Lacuna da turma vinculada = lugar da progressão** (`progressao_fora_lacuna` 12000, migration
  018): se a turma vinculada tem turno bloqueado DENTRO do expediente do curso dela
  (`lacunasDaTurma()`; o noturno do médio não conta), cada encontro de progressão fora dele paga
  o peso. Caso real: 2ª série sem aula na quarta de manhã para cursar Mat I/Fís I. Calibrado:
  3000/6000 deixavam a Física I na segunda à tarde; 12000 põe as duas na quarta de manhã, 1ª
  série com a manhã cheia, nenhum professor sem a flag com dias separados.
- **Falhas depois da otimização** (`reagendarFalhas()`, fase 4c): a busca local só rodava ANTES
  de otimizar; com a lacuna de quarta + S10 o Projeto Integrador II ia para o limbo tendo 2
  lugares livres no fim. Agora tenta de novo (candidato direto, depois `buscaLocal()`). Fora: `violaPosicaoNoDia` e
  `turmaLiberada` olham só a turma própria. Simulação 2027/1 (Mat I + Fís I → 2ª série): 0
  coincidências, mesmos dias de professor, 2ª série 8→16 aulas à tarde (38+6 > 30 da manhã).
- **1º tempo vago (dez/2026)**: nada penalizava o turno da turma começar depois do 1º tempo
  (`janela_turma` só conta buraco ENTRE aulas) e o S5 `horario_extremo` (distância do início ao
  MEIO do período do curso) desempatava para o mais tarde — caso real: Projeto Integrador II do
  noturno sempre 19:45 com 19:00 vago. Inverter o S5 ("começar cedo no turno") foi testado e
  NÃO serve: muda o caminho do guloso inteiro (médio 20→26 aulas à tarde, mais professores com 3
  dias; o valor do peso nem importa, só a direção). Solução: passe final
  `puxarParaInicioDoTurno()` — a 1ª aula da turma no turno vai para mais cedo no MESMO dia se o
  custo sem o S5 não piorar. Qualidade idêntica nos dois semestres, turnos vagos 11→7 / 11→9.
- **"Permite lacunas"** (`professores.permite_lacunas`, migration 012, checkbox no cadastro, selo na
  listagem): `distanciaDias()` conta qualquer distância entre dias como 1 — o professor continua
  preferindo POUCOS dias, só não precisam ser seguidos. Fica fora de `professoresForaDoAlvo()`.

### Pesos soft (defaults no código; `configuracoes_soft` alimenta o formulário; POST sobrescreve)

Filosofia definida pelo usuário (jun/2026):
- Janelas DENTRO do dia do professor são IRRELEVANTES (`janela_professor=0`,
  `balancear_professor=0`). Janelas das turmas importam (`janela_turma=8`).
- O que importa: **mínimo E alvo de 2 dias de aula por professor, adjacentes**.
  `compactar_professor=2500` (3º dia em diante custa peso×distância; empilhar tudo em 1 dia
  custa peso×0.4), `preferencia_dia2=2000` (2º dia longe do 1º custa peso×distância).
  `garantirDoisDias()` força o mínimo para quem tem 2+ aulas.
- Calibração SEMPRE por simulação a seco com os dados reais antes de mudar defaults.

## Convenções não-óbvias

- Trocar professor na atribuição sincroniza a grade gerada (`salvarAtribuicoes`): troca
  1-para-1 no mesmo slot usa `sincronizarProfessorHorarios` (CASE antigo→novo); professor
  adicionado/removido (estrutura de slots mudou) usa `redistribuirEncontros` (mesma regra
  do gerador: teto nos primeiros slots, ordem dia/hora). Conflitos resultantes vão ao limbo.
- Salvar na atribuição clássica só volta para `/horarios` quando **não sobra** disciplina sem
  professor nem sem sala; caso contrário permanece na tela (decisão do usuário). O quadro
  (ver abaixo) permanece SEMPRE, completo ou não.
- Na atribuição clássica, os relatórios **Disciplinas por professor** (carga por NDA, com
  total e média por professor — média sobre TODOS do NDA, inclusive os sem disciplina) e
  **Ocupação das salas** abrem em **modais** pelos botões do cabeçalho, não no fim da página
  (decisão do usuário). Refletem o que está SALVO, não os dropdowns ainda não salvos.
- **Limbo**: `horarios.dia_semana = 0` = disciplina sem horário (zona de limbo por turma na
  grade, drag & drop). Excluído de exportações (`semLimbo()`) e da API stats; presente em
  `porGeracao()` (a grade precisa).
- Cada geração SUBSTITUI a anterior (`DELETE FROM geracoes WHERE semestre_id`) — decisão do
  usuário: Regerar = reset intencional.
  **Regerar exige digitar `REGERAR`** (`HorariosController::FRASE_REGERAR`, decisão do usuário):
  padrão `<form data-confirmar-frase="..." data-confirmar-msg="o que se perde">` — janela única
  em `app.js`, que envia `confirmacao`; `gerar()` confere de novo no servidor (só quando o semestre
  já tem `horarios`; a 1ª geração segue com `confirm()` simples) ANTES de gravar pesos ou apagar.
  Usar o mesmo padrão para outra ação que destrua trabalho. `POST /api/gerar` não tem a trava. Não exibir "Geração #id" na UI (sem significado).
- Grade (`app/Views/horarios/grade.php`): **linhas de horário com altura fixa**
  (`tr.slot-row` 70px na tela / 44px no papel; `tr.intervalo-row` menor), para um bloco de N
  aulas ficar N vezes maior que um de 1 aula — sem isso a linha se ajusta ao conteúdo e um
  bloco de 2 aulas fica do tamanho de um de 1. O `.disc-block` é posicionado sobre a célula
  (`position:absolute`; altura percentual não resolve dentro de `<td>`). Drag & drop com swap (soltar sobre célula ocupada
  troca — `POST /horarios/geracao/trocar`), Desfazer via sessionStorage (`sgaUndo`; mover
  retorna `anterior`), filtros curso/turma/professor/sala (filtro ativo = somente leitura,
  sem JS de drag), relatório vivo da grade (painel persiste aberto via localStorage),
  impressão por turma (1/página, `@media print`; modal `#modalImprimir` escolhe as turmas
  por checkbox — o JS **retira do DOM** as não selecionadas antes de `print()` e as devolve
  no `afterprint`, deixando marcadores de comentário no lugar. Esconder com `display:none`
  NÃO serve: o bloco oculto ainda conta para `.turma-bloco + .turma-bloco { break-before }`
  em alguns navegadores e sai folha em branco. O bloco `@media print` também **compacta**
  a tabela com `!important` e aplica `zoom: 0.85` (afeta o layout no Firefox 126+/Chrome;
  `0.75` em retrato, via classe `print-retrato` no `<html>`) — o modal tem seletor de
  orientação, que reescreve o `<style id="regra-pagina">` (`@page` não aceita seletor); o
  botão **Exportar PDF** abre o MESMO modal (`data-modo="pdf"`) mas baixa o arquivo gerado no
  servidor: `GET /horarios/geracao/{id}/exportar/pdf?turmas=1,2&orientacao=landscape|portrait`
  → `PdfExporter` (FPDF vendorizado em `lib/fpdf`, PHP puro, sem Composer; `lib/` bloqueada
  por `.htaccess` e pelo `router.php`). A conversão UTF-8→CP1252 é feita à mão no
  `PdfExporter::txt()` (mbstring é proibido e o PHP do desktop não habilita iconv). A
  exportação CSV foi retirada só da grade, segue em `gerar.php`/`detalhe.php` —
  sem folga, a turma mais alta passa da área útil (impressora real impõe margens > 8mm do
  `@page`) e o cabeçalho repetido cai numa 2ª página que parece vazia) e "todos por professor"
  (`/horarios/geracao/{id}/imprimir/professores`), verificador de conflitos para aluno
  multi-período (`POST .../conflitos`, nomes 1/linha).
- **Filtro de professor na grade = tabela única** (decisão do usuário): com `professor_id`, a tela
  não agrupa por curso/turma; mostra a semana inteira dele (`GradeLayout::montarPorProfessor()` +
  `_grade_professor.php`). Posição proporcional ao relógio (`--pm` = px por minuto), porque as
  malhas dos cursos não coincidem (45/60 min, intervalos diferentes). A faixa do bloco traz
  curso – turma. Os outros filtros seguem por turma. Intervalo só
  aparece onde divide uma disciplina, e só na coluna daquele dia (decisão do usuário).
- `FeasibilityChecker::verificar(semestreId)` roda em `/horarios` e na tela de atribuição:
  encontro maior que os slots do dia, demanda semanal > capacidade da turma, professor sem
  disponibilidade.
- Cores: blocos com fundo = cor primária do professor + sufixo alpha `59` (~35%), faixa inferior
  na cor secundária com o nome do professor. A cor do texto NÃO é fixa: sai de
  `ColorHelper::textoSobre()` (luminância relativa WCAG), que devolve `#000` ou `#fff` — o que
  contrastar mais. O corpo do bloco é medido com a MESMA opacidade do fundo (`alpha 0.35`,
  composto sobre branco), senão a medição não corresponde ao que se vê; a faixa é medida na
  secundária cheia. Branco fixo na faixa sumia em secundárias claras (âmbar, lima, índigo
  claro). Mesma regra no PDF (`PdfExporter`) e na listagem de professores, onde o fundo é a
  primária CHEIA (sem alpha) — por isso lá o texto alterna preto/branco com frequência.
- **Unicidade de cor é POR NDA, não global** (a paleta tem 50 pares; com ~100 professores não
  fecha globalmente, e o que se compara na grade são professores do mesmo NDA). O CRUD de
  professores lista **agrupado por NDA**, cada grupo com um botão *Corrigir cores*
  (`POST /professores/corrigir-cores` com `nda_id`; `nda_id=0` = sem NDA). Ele só reatribui os
  DUPLICADOS — a 1ª ocorrência (menor id) mantém a cor, para não perder a referência visual de
  quem já conhece o professor pela cor — e prefere pares cuja cor PRIMÁRIA ainda esteja livre,
  já que é ela que pinta o bloco. Cor fora da paleta é preservada se for única no grupo.
- **Linha clicável nos CRUDs**: `<tr data-href="URL de edição">` (a MESMA URL do botão de
  editar) — handler único delegado em `assets/js/app.js`, cursor em `app.css`. Ignora cliques em
  link/botão/form/input da linha e com texto selecionado; Ctrl/⌘ ou botão do meio = nova aba.
  Listagem nova com botão de editar deve seguir o padrão; não criar handler por tela.
- Em atributos `on*="..."` o escopo inclui o `document`: `URL` sozinho vira `document.URL` (string)
  e `new URL(...)` quebra com "URL is not a constructor". Usar `new window.URL(...)`.
- Backup: item de menu `/backup` (`BackupController`). Exportar = `GET /backup/exportar`
  (`VACUUM INTO` → `.sqlite` em `backups/` + download). Importar = `POST /backup/importar`
  (upload `.sqlite`, valida `integrity_check`, salva `pre_import_*` e substitui o arquivo do
  banco, removendo `-wal`/`-shm` antigos). Tudo via PHP/pdo_sqlite, sem binários externos.
- Copiar semestre: dropdown em `/horarios` (aparece com 2+ semestres) — leva atribuições
  **e a grade** (`geracoes` + `horarios`, contadores recalculados), ambas filtradas pela
  oferta do destino (`d.semestre_oferta & destino.semestre`). A grade do destino é sempre
  substituída (mesmo se a origem não tiver grade), para não sobrar horário apontando para
  atribuição trocada. Redireciona para a grade copiada.

## Disponibilidade do professor por turno (ago/2026)

O cadastro do professor NÃO tem mais faixas de hora: é uma grade de **3 turnos × 5 dias**
(15 retângulos) e cada um cicla em 3 estados ao clique — decisão do usuário.

- `disponibilidade_professor` guarda `(professor_id, dia_semana, turno, estado)` — só o NOME
  do turno, nenhuma hora. As faixas ficam na tabela `turnos`, editáveis em **`/configuracoes`**
  (`ConfiguracoesController` + `Turno::todos()/salvar()`); `config/app.php` (`turnos`) virou só
  fallback/semente para banco sem a migration 002. As faixas devem ser CONTÍGUAS (07:00–12:00 /
  12:00–18:00 / 18:00–23:00): um vão vira zona morta onde nada pode ser agendado — a tela avisa
  sobre vãos e sobreposições, mas não bloqueia o salvamento.
- Na tela de configuração **só as horas** são editáveis. Chave e nome do turno são fixos: a
  chave é referenciada por `disponibilidade_professor.turno`, e renomear/remover deixaria
  linhas órfãs.
- `estado = 1` verde (pode) · `estado = 2` interrogação (só se não houver verde viável) ·
  **vermelho = ausência de linha** (é assim que "não pode" sempre foi representado).
- No gerador, `preferenciaProfessor()` devolve `null|1|2` num lookup `[prof][dia][turno]`.
  Uma aula pode ATRAVESSAR turnos (ex.: 6 aulas seguidas): todos os turnos tocados precisam
  estar liberados, e basta um amarelo para a aula inteira contar como amarela.
- O amarelo é implementado como peso soft `turno_reserva` (50000), deliberadamente maior que a
  soma dos demais softs no pior caso (~25k), para que um verde SEMPRE vença um amarelo na
  escolha de uma mesma aula. Continua soft: sem verde viável, o amarelo é usado. Como o
  agendamento é guloso, isso é preferência forte, **não garantia global** — outra atividade
  pode ter tomado o verde antes.
- Migrations: `001_disponibilidade_por_turno.sql` recria a tabela e deixa todos os professores
  existentes com os 15 retângulos VERDES (estado de fato do sistema antes da mudança);
  `002_turnos_configuraveis.sql` cria a tabela `turnos` semeada com as três faixas padrão.
- Mudar as faixas NÃO altera grades já geradas (os `horarios` têm hora própria), mas muda o
  significado do que cada professor marcou — vale regerar depois.

## Lacunas da turma (ago/2026)

Turmas também têm turnos bloqueados — ex.: "1A não tem aula na quarta à tarde". Mesma grade
3 turnos × 5 dias do professor, com os **mesmos três estados** (pode / evitar / não pode; o
"evitar" entrou em dez/2026, migration 011).

- `disponibilidade_turma` guarda `(turma_id, dia_semana, turno, estado)`. **Presença = pode ter
  aula (`estado` 1 verde, 2 amarelo "evitar"); AUSÊNCIA = bloqueado** — mesma convenção de
  `disponibilidade_professor`. Tudo que só pergunta "pode?" (grade, `FeasibilityChecker`,
  `turmaLiberada()`) continua olhando só a presença: amarelo É liberado.
- **"Evitar" (S8, `turno_evitar_turma` = 500 por AULA no turno amarelo)**: caso real = médio prefere
  a manhã, mas a manhã (6 aulas × 5 = 30) não comporta 36–38 aulas/semana — a tarde é usada no que
  sobrar, por isso é soft. Calibrado a seco: 1500+ já devolve lacunas de dias aos professores.
- No gerador, `turmaLiberada()` é restrição DURA, checada antes da do professor (corta candidatos
  mais cedo). Uma aula que atravessa turnos exige todos eles liberados. `getDiasDisponiveis()`
  também intersecta os dias da turma, para a ordenação MCF refletir a restrição real.
- Sem espaço nos turnos liberados, a disciplina vai para o **limbo** — decisão do usuário.
- **Atravessar o almoço (S9, `atravessar_almoco` = 6000 por encontro, TODAS as turmas)**: encontro
  que engloba um intervalo do curso contendo a fronteira entre dois turnos (almoço 11:50–13:30
  contém 12:30; vale também para o jantar). Recreio dentro do turno não conta. Soft: sem
  alternativa, atravessa. Sozinho já levou o médio de 48 para 30 aulas à tarde em 2027/1.
- Simulação a seco 2027/1 (tarde do médio em amarelo, só em memória): médio 24 aulas à tarde
  (mínimo possível 20), 0 encontros atravessando o almoço, 0 professores com dias separados.
  Ressalva conhecida: `janela_turma` conta o almoço como janela (o total sobe sem buraco real).
- `FeasibilityChecker` desconta as lacunas ao calcular a capacidade da turma
  (`capacidadeTurma()`) e avisa quando a turma não tem nenhum turno liberado.
- A listagem `/turmas` mostra uma prévia só-leitura da grade (`.mini-turnos`, cores
  `.disp-sim/.disp-nao`), carregada em UMA consulta (`Turma::turnosLiberadosTodas()`).
- Migration `003_disponibilidade_turma.sql` libera os 15 turnos de toda turma existente
  (comportamento anterior). Turma nova ou importada também nasce liberada em tudo.

## Anotações na grade (ago/2026)

Anotações livres para horários pontuais (ex.: "Reposição do dia 10/02"), presas à GERAÇÃO —
somem quando ela é substituída, que é o desejado para uma semana específica.

- **No bloco**: coluna `horarios.observacao`. Fica na própria linha, então acompanha o bloco
  quando ele é arrastado. Uma aula de N tempos vira N blocos com o MESMO `data-horario-id`:
  o JS precisa pintar/limpar a anotação em TODOS eles.
- **No nome da turma**: tabela `anotacoes_turma (geracao_id, turma_id, texto)`, com CASCADE em
  `geracoes` — não há linha única de turma dentro da geração.
- UI: duplo clique no bloco, lápis no cabeçalho da turma; ambos abrem `#modalAnotacao`.
  **Salvar com texto vazio REMOVE** — é a forma de apagar. `POST /horarios/geracao/anotar`.
- Aparecem na grade, na impressão, no PDF (por turma e nas agendas de professor/sala).
  No PDF do bloco a posição vem do `GetY()` pós-MultiCell, porque o nome da disciplina pode
  ocupar mais de uma linha; um deslocamento fixo não cabia na altura de um slot.
- Truncadas em 200 caracteres com PCRE `/us` (mbstring é proibido no projeto).

## Exportação unificada da grade (ago/2026)

Um botão **Exportar** → escopo (turma | professor | sala) → modal com orientação, seleção de
turmas (só no escopo turma) e três botões: PDF, PNG, Imprimir.

- **Turma** usa a malha do `GradeLayout`. **Professor e sala** usam layout de AGENDA
  (`imprimir_agenda.php` + `PdfExporter::gerarAgenda()`), porque `GradeLayout` amarra turno e
  duração de aula ao CURSO da turma e um professor atravessa cursos com turnos diferentes.
- **PNG é gerado no navegador** (html2canvas vendorizado em `assets/vendor/`): rasterizar no
  servidor exigiria imagick, que o PHP embutido do app desktop não tem.
- Professor/sala abrem a página de agenda com `?acao=imprimir|png`, que se encarrega sozinha.
- Bootstrap 5 não tem submenu aninhado: por isso o formato são botões no rodapé do modal, e
  não um segundo nível de menu.

## Quadro de atribuição — drag & drop (set/2026)

Segunda tela de atribuição (`/horarios/{id}/atribuir/quadro`, `atribuir_quadro.php`), ao lado
da clássica com dropdowns — **não a substitui**: fila de disciplinas à esquerda (25%),
professores como áreas de soltura à direita (75%). Edição 100% local; nada vai ao servidor até
o Salvar, que reusa `Semestre::salvarAtribuicoes()` e volta para o próprio quadro.

- **Só atribui professores, mas o POST leva as salas** em campos ocultos com o valor atual:
  `salvarAtribuicoes()` apaga `semestre_disciplina_salas` inteira e só regrava as chaves que
  chegarem. Disciplina ausente do POST perderia a sala — por isso TODA disciplina é enviada,
  mesmo sem professor (`atribuicao[id][1]=""`).
- Slots sempre **densos** (1..n sem buraco): o gerador divide os encontros por slot (teto nos
  primeiros), e um buraco no slot 1 mudaria a divisão em silêncio.
- **Layout em flexbox, não em grid** (`.prof-grid` = `flex-wrap`, cartão com
  `flex-basis: calc((100% - 1rem)/3)`, cabeçalho de NDA com `flex: 0 0 100%` para quebrar a
  linha). Com CSS Grid, o cálculo de altura das linhas e o `grid-column: 1/-1` do cabeçalho
  falhavam em alguns navegadores: cartões sobrepostos e cabeçalho espremido numa coluna.
  Não reproduzia em Chromium — não trocar de volta.
- `align-items: flex-start` = cada cartão com a altura das suas disciplinas; o padrão
  (`stretch`) estica todos até o mais alto da linha.
- **Nunca reconstruir o painel durante um arrasto.** O destaque de NDA usa `pintarDestaque()`,
  que só liga/desliga classes. Um `innerHTML` no `dragstart` remove do DOM o próprio chip
  arrastado e o navegador CANCELA o drag — sintoma: arrastar da fila funciona, de um professor
  para outro não.
- Altura dos painéis medida em JS (`ajustarAltura`), não em CSS: o que fica acima varia com os
  alertas de flash e de viabilidade, e um `calc(100vh - Npx)` fixo fazia a página passar de
  100vh. Remedir em três gatilhos — `resize`, `closed.bs.alert` **preso em cada alerta**
  (o Bootstrap remove o elemento ANTES de disparar o evento, então no `document` ele não
  chega) e um `ResizeObserver` no `.content-wrapper` (recolher a barra lateral muda a largura,
  não a altura, e não passa pelo `resize`). Piso de 240px: em janela baixa com muitos avisos a
  página volta a rolar, e isso é preferível a um painel inutilizável.
- Clicar no bloco "prende" a disciplina e clicar no professor atribui (Esc cancela) — com
  ~75 disciplinas e ~20 professores, rolar dois painéis segurando o mouse é inviável.
- Ordem dos professores por **NDA (padrão)** ou A–Z, persistida em `localStorage`
  (`sgaQuadroOrdemProf`); sem isso ela se perderia a cada Salvar, que recarrega a tela.
  Na ordem por NDA há cabeçalho de grupo; em A–Z o NDA vai numa etiqueta no cartão.
- Filtro **"menos de 10 aulas"** (`LIMITE_AULAS`) conta presenciais **+ EaD**, como a carga
  semanal do relatório — não a carga relógio.
- Desfazer com pilha de 50: `mutar()` empilha **um gesto** (mover = tirar + pôr = 1 passo) e
  só quando o estado muda de fato.

## Professor "ativo até" (out/2026)

Fim de contrato sem inativar: `professores.ativo_ate_ano` + `ativo_ate_semestre` (migration 010;
NULL = sem data de saída). Regra única em `Professor::condNoSemestre()` (ativo E
`ano*10+período` do semestre ≤ o "ativo até") — usar SEMPRE ela, não `ativo = 1`, em tudo que
é por semestre (dropdowns/quadro via `Professor::doSemestre()`, relatório de carga, importação
em massa, cópia de semestre).
- `doSemestre()` inclui também quem está FORA do período mas JÁ atribuído no semestre
  (`fora_periodo = 1`, rótulo "(fora do período)"): sem a opção, o dropdown mostraria "Sem
  professor" e salvar a tela clássica apagaria a atribuição e mexeria na grade. Inativar
  alguém não pode afetar semestre em andamento.
- Os filtros de professor da grade (por turma e por sala) também usam `doSemestre(semestreId,
  geracaoId)` — com a geração, entra ainda quem tem aula nela, para o filtro nunca esconder bloco.
- Copiar semestre não leva atribuições de quem não leciona no destino (slots renumerados
  1..n); os horários copiados ficam com o professor antigo até alguém ser atribuído —
  `redistribuirEncontros` passa as aulas ao novo, mantendo dia/hora. `FeasibilityChecker`
  avisa enquanto sobrar professor fora do período em atribuição ou grade.
- Importar backup limpa `$_SESSION['sga_migr_ok']`: o `.sqlite` pode ser de schema antigo.

## Verificação de atualização (set/2026)

`UpdateChecker` consulta `releases/latest` do GitHub e mostra o resultado em `/atualizacoes` e
num aviso no menu. Cache em `database/update_check.json`: **1 dia** quando dá certo, **1h**
após falha (antes a falha ficava 24h e a tela dizia "Não foi possível consultar o GitHub").
- **Não depender da extensão curl**: o PHP do servidor de dev não a tem. Sem curl, cai para
  `file_get_contents` com stream context (precisa de `allow_url_fopen` + `openssl`).
- Status HTTP via `http_get_last_response_headers()` (PHP 8.4+), com fallback para
  `$http_response_header` (deprecado no 8.5, mas é o que existe no PHP 8.3 do desktop).
- Release: subir `config/app.php` (`version`), commit, tag anotada `vX.Y.Z` e push da tag —
  o workflow `desktop-build.yml` gera o instalador e cria a Release.

## Decisões do usuário (não sugerir de novo)

- Sem capacidade de sala. Sábado não é letivo (grade renderiza só
  seg–sex). NDAs mantidos (ajudam a visualizar professores). Sem histórico de gerações.

## Autenticação (jun/2026)

Login por sessão com **perfil único** (acesso total; sem papéis/permissões). Tabela `usuarios`
(`senha_hash` = `password_hash`/bcrypt). **Sem usuário padrão**: o `schema.sql` não semeia admin.
`App\Core\Auth` (`check/user/id/login/logout`); a guarda em `index.php` (antes do `dispatch`),
quando não há sessão, checa `COUNT(*) usuarios` — se **0**, redireciona para `/setup` (cadastro
do 1º usuário, `AuthController@setup`, loga em seguida); senão para `/login`. Telas `/setup` e
`/login` são standalone (`auth/setup.php`, `auth/login.php` via `View::renderPartial`). CRUD em
`/usuarios` (não pode excluir/desativar a
si mesmo nem deixar o sistema sem usuários). Logout em `/logout`.

## Banco SQLite (jul/2026)

Migrado de MySQL para **SQLite** (decisão do usuário: app monousuário, em dev). `App\Core\Database`
seleciona o driver por `config/database.php` (`$cfg['driver']`): `sqlite` (padrão) ou `mysql`
(mantido via env `DB_DRIVER=mysql` para acessar o banco legado). SQLite habilita
`PRAGMA foreign_keys=ON` e `journal_mode=WAL` por conexão. Arquivo em `database/sga.sqlite`
(gitignored; bloqueado na web por `database/.htaccess` e no desktop pelo `router.php`).
No localhost o arquivo é de `www-data` (Apache mod_php grava). Requer a extensão `pdo_sqlite`.
Schema em dialeto SQLite (`schema.sql`); versão MySQL histórica em `schema.mysql.sql`.
Migração de dados única: `database/migrate_mysql_to_sqlite.php` (só lê o MySQL).
**Dialeto**: NUNCA usar sintaxe MySQL-only — `UPDATE/DELETE ... JOIN` (usar subconsulta no
WHERE), `INSERT IGNORE` (usar `INSERT OR IGNORE`), `TIME_TO_SEC/TIMEDIFF` (aritmética
`substr(hora,1,2)*60+substr(hora,4,2)`), `NOW()` (usar `?` + `date('Y-m-d H:i:s')` do PHP —
`CURRENT_TIMESTAMP` do SQLite é UTC, 3h à frente). Comparação de texto é case/acento-SENSÍVEL
(MySQL não era); para matching de nomes usar `LOWER()` dos dois lados.
**Horas**: colunas de hora são TEXT e comparam lexicograficamente — TODO valor gravado em
`horarios.hora_inicio/hora_fim` deve ser "HH:MM:SS" via `TimeHelper::toHms()` (o MySQL
normalizava "HH:MM"→"HH:MM:SS" na coluna TIME; o SQLite não, e formato misto gera falso
conflito no drag & drop: `'10:20:00' > '10:20'` é true como string).

## Migrations (jul/2026)

`database/migrate.php` (runner sem framework) + `database/migrations/NNN_*.sql` (incrementais)
+ tabela `schema_migrations`. `schema.sql` = schema completo para bancos **novos**; migrations
= deltas para atualizar bancos **existentes** sem perder dados.
- `php database/migrate.php` (up) aplica pendentes; `status` lista; `baseline` marca as atuais
  como aplicadas **sem** rodar (para banco que já está no estado do `schema.sql`).
- Desktop: `main.js` roda `baseline` ao criar o `.sqlite` novo (`ensureDatabase`) e `up` em
  toda abertura → "instalar por cima" atualiza o schema automaticamente.
- **Web: aplicação automática.** `index.php` chama `Migrator::verificarNoBoot()` em TODA
  requisição (não só no login — quem já tem sessão aberta passaria direto e rodaria código novo
  contra schema velho). Custo normal é um `filemtime()` no diretório de migrations, comparado
  com um carimbo na sessão; só quando a data muda é que consulta o banco.
- `database/install.php` faz **baseline** ao criar o banco (igual ao `main.js` do desktop):
  banco novo nasce no estado do `schema.sql`, então as migrations são marcadas sem executar.
  Sem isso o banco ficava fora do controle e a atualização automática se recusava a agir.
- **Trava de segurança:** só aplica se `schema_migrations` EXISTIR. Num banco criado do
  `schema.sql` sem baseline, aplicar às cegas é destrutivo — a 001 faz
  `DROP TABLE disponibilidade_professor`. Nesse caso a tela de login pede
  o comando correto para o caso, e nada é alterado: banco já no schema atual precisa de
  `baseline` (marcar sem executar); banco antigo precisa de `up` (executar de fato). A
  distinção sai de `Migrator::schemaAtual()` — sugerir o errado deixaria o schema desalinhado.
- Migration que falha derruba a requisição com uma página 500 explicando o erro: schema
  desalinhado quebraria em SQL no meio de qualquer tela.
- `Migrator::aplicar()` usa lock de arquivo — dois acessos simultâneos não aplicam a mesma
  migration duas vezes. O CLI (`migrate.php up`) delega ao MESMO `Migrator`.
- **Servidor de produção (fazer 1× em banco legado):** `php database/migrate.php baseline`.
- Conexão via `config/database.php` (env `DB_*`); o `exec()` do PDO roda múltiplos comandos por
  arquivo.
