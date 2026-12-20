<?php

namespace App\Services;

use App\Core\Database;
use App\Models\{Curso, Sala};

/**
 * Motor de geração automática de horários acadêmicos.
 *
 * Algoritmo:
 *  1. Cria lista de "atividades" a agendar (1 por encontro de cada disciplina).
 *  2. Ordena por dificuldade (MCF - Most Constrained First).
 *  3. Para cada atividade, gera candidatos válidos (dia, hora_inicio, sala)
 *     considerando TODAS as restrições de tempo real (sem períodos fixos).
 *  4. Pontua os candidatos com as restrições soft configuráveis.
 *  5. Atribui o melhor candidato.
 *  6. Registra conflitos e inviabilidades.
 *  7. Fase de busca local: tenta realocar atividades falhas via swap.
 */
class ScheduleGenerator
{
    // ── Estado interno ─────────────────────────────────────────────
    /** @var array<int, array<int, array[]>> [professor_id][dia] = [[inicio,fim],...] */
    private array $ocupacaoProfessor = [];

    /** @var array<int, array<int, array[]>> [turma_id][dia] */
    private array $ocupacaoTurma = [];

    /** @var array<int, array<int, array[]>> [sala_id][dia] */
    private array $ocupacaoSala = [];

    /** Atividades já agendadas: [atividade, dia, inicio, fim, sala_id] */
    private array $agendados = [];

    /** Atividades que não puderam ser agendadas */
    private array $falhas = [];

    // ── Dados carregados do banco ──────────────────────────────────
    private array $cursos       = [];
    private array $intervalos   = [];  // [curso_id][dia] = [[inicio,fim],...]
    private array $professores  = [];  // [id] = dados
    private array $disponibilidade = []; // [professor_id][dia] = [[inicio,fim],...]
    private array $salas        = [];
    private array $salasPorDisciplina = []; // [disciplina_id => sala_id]

    /** Pesos das restrições soft */
    private array $pesos = [
        // Janelas do professor e balanceamento diário zerados por decisão do
        // usuário: não importa o horário dentro do dia, só a quantidade de dias
        'janela_professor'    => 0.0,
        'janela_turma'        => 8.0,
        'agrupa_disciplina'   => 5.0,
        'distribuicao_semana' => 3.0,
        'horario_extremo'     => 0.01,
        'balancear_professor' => 0.0,
        'compactar_professor' => 2500.0,
        'preferencia_dia2'    => 2000.0,
        // Turno marcado com "?" (só se precisar). O valor é deliberadamente
        // maior que a soma dos outros softs no pior caso (~25k), para que um
        // turno verde SEMPRE vença um amarelo na escolha de uma mesma aula.
        // Continua sendo soft: se não houver verde possível, o amarelo é usado.
        'turno_reserva'       => 50000.0,
        // Turno "evitar" (amarelo) da TURMA, por aula: ex.: médio prefere a
        // manhã, mas a manhã não comporta a carga semanal inteira — a tarde é
        // usada no que sobrar. Calibrado a seco (ver CLAUDE.md).
        'turno_evitar_turma'  => 500.0,
        // Encontro que atravessa o intervalo entre dois turnos (almoço/jantar),
        // em qualquer turma. Soft: sem alternativa, atravessa.
        'atravessar_almoco'   => 6000.0,
        // Progressão parcial: vão na turma vinculada (a aula da progressão é
        // assistida só por parte dos alunos). Por encontro de progressão:
        // turno da turma inteiro livre = 0, vão na ponta do turno = ponta,
        // vão entre aulas da própria turma = meio. Calibrado a seco.
        'progressao_meio'     => 3000.0,
        'progressao_ponta'    => 800.0,
        // Turma vinculada COM turno bloqueado (lacuna) no horário do curso: a
        // progressão deve cair nele — ex.: 2ª série sem aula na quarta de manhã
        // para fazer Matemática I/Física I. Por encontro fora da lacuna.
        'progressao_fora_lacuna' => 12000.0,
    ];

    /** Quantidade de atividades por professor (para ordenação MCF) */
    private array $cargaAtividadesProfessor = [];

    /** Cache de slots de aula: [curso_id][dia] = [['inicio','fim'],...] */
    private array $slotsCache = [];

    /** Faixas dos turnos em minutos: [chave] = ['inicio'=>int,'fim'=>int] */
    private array $turnos = [];
    /** Cache de lacunasDaTurma(): [turma_id] = [dia][turno] = true */
    private array $cacheLacunas = [];

    /** Turnos liberados por turma: [turma_id][dia][turno] = 1 (pode) | 2 (evitar) */
    private array $disponibilidadeTurma = [];

    private int $geracaoId;
    private int $semestreId;

    // ──────────────────────────────────────────────────────────────
    public function __construct(int $geracaoId, int $semestreId, array $pesos = [])
    {
        $this->geracaoId  = $geracaoId;
        $this->semestreId = $semestreId;
        $this->pesos      = array_merge($this->pesos, $pesos);
    }

    // ──────────────────────────────────────────────────────────────
    public function gerar(): array
    {
        $this->log('Iniciando carregamento de dados...');
        $this->carregarDados();

        $atividades = $this->criarAtividades();
        $total      = count($atividades);
        $this->log("Total de atividades a agendar: {$total}");

        // Carga de atividades por professor (professores mais carregados primeiro)
        foreach ($atividades as $a) {
            $this->cargaAtividadesProfessor[$a['professor_id']] =
                ($this->cargaAtividadesProfessor[$a['professor_id']] ?? 0) + 1;
        }

        // ── Fase 1: Ordenação MCF ──────────────────────────────────
        usort($atividades, [$this, 'compararDificuldade']);

        // ── Fase 2: Agendamento greedy ─────────────────────────────
        foreach ($atividades as $atividade) {
            $candidatos = $this->gerarCandidatos($atividade);

            if (empty($candidatos)) {
                $this->falhas[] = $atividade;
                continue;
            }

            usort($candidatos, fn($a, $b) => $a['score'] <=> $b['score']);
            $this->atribuir($atividade, $candidatos[0]);
        }

        // ── Fase 3: Busca local – tenta realocar falhas ───────────
        if (!empty($this->falhas)) {
            $this->log('Tentando realocar ' . count($this->falhas) . ' atividades falhas...');
            $this->buscaLocal();
        }

        // ── Fase 4: Otimização (simples + compostos, alternados) ────────
        $this->otimizarTudo();

        // ── Fase 4c: falhas de novo, na grade já otimizada ──────────
        $this->reagendarFalhas();

        // ── Fase 5: Mínimo de 2 dias de aula por professor ─────────
        $this->garantirDoisDias();

        // ── Fase 5b: não deixar vago o 1º tempo do turno da turma ──
        $this->puxarParaInicioDoTurno();

        // ── Fase 6: Persistir resultado ────────────────────────────
        return $this->salvar($total);
    }

    // ──────────────────────────────────────────────────────────────
    // CARREGAMENTO
    // ──────────────────────────────────────────────────────────────
    private function carregarDados(): void
    {
        // Cursos com turno
        foreach (Database::fetchAll("SELECT * FROM cursos WHERE ativo = 1") as $c) {
            $c['dias_semana'] = json_decode($c['dias_semana'], true);
            $this->cursos[$c['id']] = $c;
        }

        // Intervalos por curso e dia
        foreach (Database::fetchAll("SELECT * FROM intervalos_curso ORDER BY hora_inicio") as $i) {
            $inicio = TimeHelper::toMinutes($i['hora_inicio']);
            $fim    = TimeHelper::toMinutes($i['hora_fim']);
            $dias   = $i['dia_semana'] !== null
                ? [(int)$i['dia_semana']]
                : [1, 2, 3, 4, 5, 6];
            foreach ($dias as $dia) {
                $this->intervalos[$i['curso_id']][$dia][] = ['inicio' => $inicio, 'fim' => $fim];
            }
        }

        // Professores
        foreach (Database::fetchAll("SELECT * FROM professores WHERE ativo = 1") as $p) {
            $this->professores[$p['id']] = $p;
        }

        // Faixas dos turnos (tabela `turnos`, editável em /configuracoes).
        // disponibilidade_professor guarda só o NOME do turno.
        foreach (\App\Models\Turno::todos() as $chave => $t) {
            $this->turnos[$chave] = [
                'inicio' => TimeHelper::toMinutes($t['inicio']),
                'fim'    => TimeHelper::toMinutes($t['fim']),
            ];
        }

        // Disponibilidade: [professor][dia][turno] = 1 (pode) | 2 (só se precisar).
        // Turno ausente = não pode. Lookup direto, sem varrer lista de intervalos.
        foreach (Database::fetchAll("SELECT * FROM disponibilidade_professor") as $d) {
            $this->disponibilidade[(int)$d['professor_id']][(int)$d['dia_semana']][$d['turno']] =
                (int)$d['estado'] === 2 ? 2 : 1;
        }

        // Lacunas da turma: turnos em que ela pode ter aula (1) ou deve evitar (2).
        // Ausência = bloqueado.
        foreach (Database::fetchAll("SELECT * FROM disponibilidade_turma") as $d) {
            $this->disponibilidadeTurma[(int)$d['turma_id']][(int)$d['dia_semana']][$d['turno']] =
                (int)($d['estado'] ?? 1) === 2 ? 2 : 1;
        }

        // Salas
        foreach (Database::fetchAll("SELECT * FROM salas WHERE ativo = 1") as $s) {
            $this->salas[$s['id']] = $s;
        }

        // Salas pré-atribuídas por disciplina neste semestre
        foreach (Database::fetchAll(
            "SELECT disciplina_id, sala_id FROM semestre_disciplina_salas WHERE semestre_id = ?",
            [$this->semestreId]
        ) as $row) {
            $this->salasPorDisciplina[(int)$row['disciplina_id']] = (int)$row['sala_id'];
        }
    }

    // ──────────────────────────────────────────────────────────────
    // CRIAÇÃO DAS ATIVIDADES
    // ──────────────────────────────────────────────────────────────
    private function criarAtividades(): array
    {
        $atividades = [];
        $disciplinas = Database::fetchAll(
            "SELECT d.*,
                    c.turno_inicio, c.turno_fim, c.dias_semana, c.duracao_aula_minutos,
                    sa.professor_id, sa.slot AS professor_slot
             FROM disciplinas d
             JOIN turmas t ON t.id = d.turma_id
             JOIN cursos c ON c.id = d.curso_id
             JOIN semestre_atribuicoes sa ON sa.disciplina_id = d.id AND sa.semestre_id = ?
             WHERE d.ativo = 1",
            [$this->semestreId]
        );

        // Turmas que também assistem a cada disciplina (progressão parcial):
        // [disc][turma] = quantos encontros ela assiste (null = todos)
        $extras = [];
        // Só vale em curso com progressão parcial (cursos.progressao_parcial).
        foreach (Database::fetchAll(
            "SELECT x.disciplina_id, x.turma_id, x.encontros FROM disciplina_turmas_extra x
             JOIN disciplinas dx ON dx.id = x.disciplina_id
             JOIN cursos cx ON cx.id = dx.curso_id AND cx.progressao_parcial = 1"
        ) as $x) {
            $extras[(int)$x['disciplina_id']][(int)$x['turma_id']] =
                $x['encontros'] === null ? null : (int)$x['encontros'];
        }
        // Nº do encontro dentro da disciplina, contando todos os slots de professor
        $encontroDaDisc = [];

        foreach ($disciplinas as $disc) {
            $disc['dias_semana'] = json_decode($disc['dias_semana'], true);
            $duracao      = (int)$disc['qtd_aulas'] * (int)$disc['duracao_aula_minutos'];
            $qtdProfs     = max(1, (int)($disc['qtd_professores'] ?? 1));
            $slot         = max(1, (int)($disc['professor_slot'] ?? 1));
            $totalEnc     = (int)$disc['qtd_encontros_semanais'];
            // Divide encontros entre os slots: os primeiros slots recebem o teto, os restantes o piso
            $base         = intdiv($totalEnc, $qtdProfs);
            $extra        = $totalEnc % $qtdProfs;
            $encontrosSlot = $base + ($slot <= $extra ? 1 : 0);

            for ($n = 1; $n <= $encontrosSlot; $n++) {
                $atividades[] = [
                    'disciplina_id'   => (int)$disc['id'],
                    'disciplina_nome' => $disc['nome'],
                    'disciplina_cor'  => $disc['cor'],
                    'turma_id'        => (int)$disc['turma_id'],
                    'professor_id'    => (int)$disc['professor_id'],
                    'curso_id'        => (int)$disc['curso_id'],
                    'turno_inicio'    => TimeHelper::toMinutes($disc['turno_inicio']),
                    'turno_fim'       => TimeHelper::toMinutes($disc['turno_fim']),
                    'dias_semana'     => array_map('intval', $disc['dias_semana']),
                    'duracao'         => $duracao,
                    'qtd_aulas'       => (int)$disc['qtd_aulas'],
                    'encontro_num'    => $n,
                    // 0 qualquer · 1 primeira aula do dia · 2 última aula do dia
                    'posicao_dia'     => (int)($disc['posicao_dia'] ?? 0),
                    // Turmas que também assistem: a aula ocupa a agenda delas.
                    // Com "só N encontros", vale para os N primeiros — os encontros
                    // da disciplina são iguais, então o gerador continua livre para
                    // escolher QUAL fica sem a turma vinculada.
                    'turmas_extra'    => $this->turmasExtraDoEncontro(
                        $extras[(int)$disc['id']] ?? [],
                        (int)$disc['turma_id'],
                        $encontroDaDisc[(int)$disc['id']] = ($encontroDaDisc[(int)$disc['id']] ?? 0) + 1
                    ),
                ];
            }
        }

        return $atividades;
    }

    // ──────────────────────────────────────────────────────────────
    // ORDENAÇÃO: mais restrita primeiro
    // ──────────────────────────────────────────────────────────────
    private function compararDificuldade(array $a, array $b): int
    {
        // Menos dias disponíveis → mais restrito
        $diasA = count($this->getDiasDisponiveis($a));
        $diasB = count($this->getDiasDisponiveis($b));
        if ($diasA !== $diasB) return $diasA - $diasB;

        // Aulas mais longas → mais difíceis de encaixar
        if ($a['duracao'] !== $b['duracao']) return $b['duracao'] - $a['duracao'];

        // Professores mais carregados → agendar primeiro (grade ainda vazia)
        $cargaA = $this->cargaAtividadesProfessor[$a['professor_id']] ?? 0;
        $cargaB = $this->cargaAtividadesProfessor[$b['professor_id']] ?? 0;
        return $cargaB - $cargaA;
    }

    private function getDiasDisponiveis(array $atividade): array
    {
        $diasCurso = $atividade['dias_semana'];
        $diasProf  = array_keys($this->disponibilidade[$atividade['professor_id']] ?? []);
        $diasTurma = array_keys($this->disponibilidadeTurma[$atividade['turma_id']] ?? []);
        return array_intersect($diasCurso, $diasProf, $diasTurma);
    }

    // ──────────────────────────────────────────────────────────────
    // GERAÇÃO DE CANDIDATOS
    // ──────────────────────────────────────────────────────────────
    private function gerarCandidatos(array $atividade, ?int $soDia = null): array
    {
        $candidatos = [];
        $qtdAulas   = max(1, (int)($atividade['qtd_aulas'] ?? 1));
        $diasCurso  = $atividade['dias_semana'];

        // Salas compatíveis ordenadas por preferência
        $salas = $this->salasCompativeis($atividade);

        // Aula sem sala possível → candidato sem sala (aviso)
        $salaIds = empty($salas) ? [null] : array_column($salas, 'id');

        foreach ($diasCurso as $dia) {
            if ($soDia !== null && (int)$dia !== $soDia) continue;
            // Verificar disponibilidade do professor neste dia
            if (!$this->professorDisponivelDia($atividade['professor_id'], $dia)) continue;

            // Regra dura: o professor não dá duas disciplinas DIFERENTES na
            // mesma turma no mesmo dia (decisão do usuário, dez/2026). Dois
            // encontros da MESMA disciplina no dia seguem só no soft S3.
            if ($this->professorTemOutraDisciplinaNaTurma($atividade, $dia)) continue;

            // Slots de aula do curso neste dia (mesma malha da grade visual).
            // Slots consecutivos podem atravessar um intervalo: nesse caso o
            // encontro engloba o intervalo (ex.: 07:00–11:50 com break dentro).
            $slots = $this->slotsAula($atividade['curso_id'], $dia);
            $n     = count($slots);
            if ($n < $qtdAulas) continue;

            foreach ($salaIds as $salaId) {
                // Ocupação combinada: professor + turma + (sala se houver)
                $ocupado = $this->getOcupadoCombinado(
                    $atividade['professor_id'],
                    $this->turmasDa($atividade),
                    $salaId,
                    $dia
                );

                for ($i = 0; $i + $qtdAulas <= $n; $i++) {
                    $inicio = $slots[$i]['inicio'];
                    $fim    = $slots[$i + $qtdAulas - 1]['fim'];

                    // 1. Não sobrepõe ocupações existentes
                    if (TimeHelper::overlapsAny($inicio, $fim, $ocupado)) continue;

                    // 2. A turma tem aula nesse turno? (lacunas da turma)
                    if (!$this->turmaLiberada($atividade['turma_id'], $dia, $inicio, $fim)) continue;

                    // 2b. Primeira/última aula do dia da turma (regra dura)
                    if ($this->violaPosicaoNoDia($atividade, $dia, $inicio, $fim)) continue;

                    // 3. Dentro da disponibilidade do professor.
                    //    null = turno bloqueado (ou fora de qualquer turno).
                    $pref = $this->preferenciaProfessor($atividade['professor_id'], $dia, $inicio, $fim);
                    if ($pref === null) continue;

                    // 4. Calcular score (soft constraints)
                    $score = $this->calcularScore($atividade, $dia, $inicio, $fim, $salaId, $pref);

                    $candidatos[] = [
                        'dia'     => $dia,
                        'inicio'  => $inicio,
                        'fim'     => $fim,
                        'sala_id' => $salaId,
                        'score'   => $score,
                    ];
                }
            }
        }

        return $candidatos;
    }

    /**
     * Slots de aula do curso no dia (sem os intervalos), alinhados à mesma
     * malha usada pela grade visual em HorariosController::verGrade().
     */
    private function slotsAula(int $cursoId, int $dia): array
    {
        if (isset($this->slotsCache[$cursoId][$dia])) {
            return $this->slotsCache[$cursoId][$dia];
        }

        $curso = $this->cursos[$cursoId] ?? null;
        if (!$curso) return $this->slotsCache[$cursoId][$dia] = [];

        $dur      = max(1, (int)$curso['duracao_aula_minutos']);
        $turnoIni = TimeHelper::toMinutes($curso['turno_inicio']);
        $turnoFim = TimeHelper::toMinutes($curso['turno_fim']);
        $breaks   = $this->intervalos[$cursoId][$dia] ?? [];

        $slots = [];
        $t = $turnoIni;
        while ($t < $turnoFim) {
            $break = null;
            foreach ($breaks as $b) {
                if ($t >= $b['inicio'] && $t < $b['fim']) { $break = $b; break; }
            }
            if ($break) { $t = $break['fim']; continue; }
            if ($t + $dur > $turnoFim) break;
            $slots[] = ['inicio' => $t, 'fim' => $t + $dur];
            $t += $dur;
        }

        return $this->slotsCache[$cursoId][$dia] = $slots;
    }

    // ──────────────────────────────────────────────────────────────
    // ATRIBUIÇÃO
    // ──────────────────────────────────────────────────────────────
    private function atribuir(array $atividade, array $slot): void
    {
        $entry = ['inicio' => $slot['inicio'], 'fim' => $slot['fim']];

        $this->ocupacaoProfessor[$atividade['professor_id']][$slot['dia']][] = $entry;
        foreach ($this->turmasDa($atividade) as $t) {
            $this->ocupacaoTurma[$t][$slot['dia']][] = $this->entradaTurma($entry, $atividade, $t);
        }
        if ($slot['sala_id'] !== null) {
            $this->ocupacaoSala[$slot['sala_id']][$slot['dia']][] = $entry;
        }

        $this->agendados[] = [
            'atividade' => $atividade,
            'dia'       => $slot['dia'],
            'inicio'    => $slot['inicio'],
            'fim'       => $slot['fim'],
            'sala_id'   => $slot['sala_id'],
        ];
    }

    // ──────────────────────────────────────────────────────────────
    // BUSCA LOCAL: tenta liberar espaço para atividades falhas
    // ──────────────────────────────────────────────────────────────
    private function buscaLocal(): void
    {
        $aindaFalhas = [];

        foreach ($this->falhas as $falha) {
            if (!$this->tentarRealocar($falha)) {
                $aindaFalhas[] = $falha;
            }
        }

        $this->falhas = $aindaFalhas;
    }

    /**
     * Nova tentativa para as falhas DEPOIS da otimização: a grade mudou e
     * pode ter aberto lugar. Caso real (2027/1, manhã de quarta da 2ª série
     * bloqueada + vão de progressão): Projeto Integrador II ia para o limbo
     * com 2 lugares livres no fim — a busca local só rodava antes de otimizar.
     */
    private function reagendarFalhas(): void
    {
        if (empty($this->falhas)) return;
        $antes  = count($this->falhas);
        $restam = [];
        foreach ($this->falhas as $falha) {
            $cands = $this->gerarCandidatos($falha);
            if ($cands) {
                usort($cands, fn($a, $b) => $a['score'] <=> $b['score']);
                $this->atribuir($falha, $cands[0]);
            } else {
                $restam[] = $falha;
            }
        }
        $this->falhas = $restam;
        if ($this->falhas) $this->buscaLocal();

        if (count($this->falhas) < $antes) {
            $this->log('Falhas reagendadas após a otimização: ' . ($antes - count($this->falhas)));
            $this->otimizar();
        }
    }

    /**
     * Tenta agendar a falha removendo temporariamente uma atividade já
     * agendada que compartilhe professor ou turma (recursos em conflito).
     */
    private function tentarRealocar(array $falha): bool
    {
        // Snapshot por valor: a lista real muda durante as tentativas
        foreach (array_values($this->agendados) as $agendado) {
            $mesmoProf  = $agendado['atividade']['professor_id'] === $falha['professor_id'];
            $mesmaTurma = $agendado['atividade']['turma_id'] === $falha['turma_id'];
            if (!$mesmoProf && !$mesmaTurma) continue;

            if (!$this->removerAgendado($agendado)) continue;

            $candidatos = $this->gerarCandidatos($falha);
            if (!empty($candidatos)) {
                usort($candidatos, fn($a, $b) => $a['score'] <=> $b['score']);
                $this->atribuir($falha, $candidatos[0]);

                // Tenta re-agendar a removida em outro lugar
                $candidatosRem = $this->gerarCandidatos($agendado['atividade']);
                if (!empty($candidatosRem)) {
                    usort($candidatosRem, fn($a, $b) => $a['score'] <=> $b['score']);
                    $this->atribuir($agendado['atividade'], $candidatosRem[0]);
                    return true;
                }

                // Reverter: remove a falha recém-agendada (inclusive ocupações)
                $this->removerAtribuicao(count($this->agendados) - 1);
            }

            $this->restaurarAtribuicao($agendado);
        }

        return false;
    }

    /**
     * Otimização local (hill climbing): tenta mover cada atividade agendada
     * para uma posição de score melhor no estado atual da grade. Melhora
     * janelas e a compactação da semana dos professores.
     */
    private function otimizar(int $maxPasses = 3): void
    {
        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $mudou = false;

            foreach (array_values($this->agendados) as $ag) {
                if (!$this->removerAgendado($ag)) continue;

                $candidatos = $this->gerarCandidatos($ag['atividade']);
                if (empty($candidatos)) {
                    $this->restaurarAtribuicao($ag);
                    continue;
                }

                usort($candidatos, fn($a, $b) => $a['score'] <=> $b['score']);
                $melhor = $candidatos[0];

                // Score da posição atual recalculado no mesmo estado (sem ela)
                $prefAtual  = $this->preferenciaProfessor(
                    $ag['atividade']['professor_id'], $ag['dia'], $ag['inicio'], $ag['fim']
                ) ?? 1;
                $scoreAtual = $this->calcularScore(
                    $ag['atividade'], $ag['dia'], $ag['inicio'], $ag['fim'], $ag['sala_id'], $prefAtual
                );

                if ($melhor['score'] < $scoreAtual - 0.001) {
                    $this->atribuir($ag['atividade'], $melhor);
                    $mudou = true;
                } else {
                    $this->restaurarAtribuicao($ag);
                }
            }

            if (!$mudou) break;
        }
    }

    /**
     * Movimentos compostos, avaliados pelo custo conjunto dos envolvidos.
     *
     * O otimizar() move UMA aula por vez e só aceita se ela sozinha melhorar.
     * Dois casos reais ficam presos nisso (2027/1):
     *  - turma sem folga (ex.: noturno com uma disciplina por noite): cada aula
     *    só tem um lugar livre, então reordenar as noites exige TROCAR duas
     *    aulas da turma de dia — e às vezes ainda ajustar outra aula do
     *    professor que mudou de dia (troca + ajuste);
     *  - professor com duas aulas no dia isolado: mover só uma abre um 3º dia
     *    (pior), então é preciso levar o DIA INTEIRO dele para outro dia.
     *
     * O custo comparado é a soma de calcularScore() de cada aula dos
     * professores e turmas afetados, medida com a própria aula fora da grade
     * (mesma régua do otimizar()). Nenhuma restrição dura é relaxada: toda
     * posição nova sai de gerarCandidatos().
     */
    /**
     * Hill climbing de uma aula por vez + movimentos compostos, alternados até
     * nenhum dos dois melhorar (no máximo 3 rodadas). Rodar os compostos uma
     * vez só não bastava: o passe simples seguinte mudava a grade e abria um
     * composto que ninguém mais tentava (despejo da Ed. Física em 2027/1).
     */
    private function otimizarTudo(): void
    {
        $this->otimizar();
        for ($rodada = 0; $rodada < 3; $rodada++) {
            if (!$this->otimizarCompostos()) break;
            $this->otimizar();
        }
    }

    private function otimizarCompostos(int $maxPasses = 6): int
    {
        $melhorias = 0;
        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $mudou = false;

            // 1) Replanejar a semana inteira (só de quem está fora do alvo: 3+ dias
            //    ou dias separados). Vem ANTES das trocas: elas mexem na grade
            //    e fechavam a oportunidade (Rogério + Ed. Física, 2027/1).
            foreach ($this->professoresForaDoAlvo() as $profId) {
                if ($this->tentarReplanejarSemana($profId)
                    || $this->tentarReplanejarComDespejo($profId)) {
                    $mudou = true;
                    $melhorias++;
                }
            }

            // 2) Troca de dia entre duas aulas da mesma turma (+ ajuste)
            $ags = array_values($this->agendados);
            $n   = count($ags);
            for ($i = 0; $i < $n; $i++) {
                for ($k = $i + 1; $k < $n; $k++) {
                    $a = $ags[$i];
                    $b = $ags[$k];
                    if ($a['atividade']['turma_id'] !== $b['atividade']['turma_id']) continue;
                    if ($a['dia'] === $b['dia']) continue;
                    if ($a['atividade']['disciplina_id'] === $b['atividade']['disciplina_id']
                        && $a['atividade']['professor_id'] === $b['atividade']['professor_id']) continue;
                    if ($this->tentarTroca($a, $b)) {
                        $mudou = true;
                        $melhorias++;
                        $ags = array_values($this->agendados); // estado mudou
                        $n   = count($ags);
                    }
                }
            }

            // 3) Dia inteiro do professor para outro dia
            foreach ($this->gruposProfessorDia() as $grupo) {
                if ($this->tentarMoverGrupo($grupo)) {
                    $mudou = true;
                    $melhorias++;
                }
            }

            if (!$mudou) break;
        }
        if ($melhorias) $this->log("Movimentos compostos aplicados: {$melhorias}");
        return $melhorias;
    }

    /** Professores com 3+ dias ou com dias não seguidos (sem "permite lacunas"). */
    private function professoresForaDoAlvo(): array
    {
        $dias = [];
        foreach ($this->agendados as $ag) {
            $dias[$ag['atividade']['professor_id']][$ag['dia']] = true;
        }
        $out = [];
        foreach ($dias as $profId => $ds) {
            $ds = array_keys($ds);
            sort($ds);
            $n = count($ds);
            $separados = $n >= 2 && (end($ds) - $ds[0] + 1) > $n
                && empty($this->professores[$profId]['permite_lacunas']);
            if ($n > 2 || $separados) $out[] = $profId;
        }
        return $out;
    }

    /** Agendados agrupados por professor+dia, com o estado atual. */
    private function gruposProfessorDia(): array
    {
        $grupos = [];
        foreach ($this->agendados as $ag) {
            $grupos[$ag['atividade']['professor_id'] . '-' . $ag['dia']][] = $ag;
        }
        return array_values($grupos);
    }

    /** Fotografia do estado mutável, para desfazer uma tentativa. */
    private function estado(): array
    {
        return [$this->ocupacaoProfessor, $this->ocupacaoTurma, $this->ocupacaoSala, $this->agendados];
    }

    private function restaurarEstado(array $e): void
    {
        [$this->ocupacaoProfessor, $this->ocupacaoTurma, $this->ocupacaoSala, $this->agendados] = $e;
    }

    /**
     * Custo das aulas que envolvem os professores/turmas dados: soma do
     * calcularScore() de cada uma com ela mesma fora da grade.
     */
    private function custoAfetados(array $profs, array $turmas): float
    {
        $total = 0.0;
        // Tira cada aula da grade só pelo tempo de medir. Caminho rápido, sem
        // removerAgendado()/restaurarAtribuicao(): esses comparam arrays
        // inteiros e reindexam a lista, e aqui isso roda milhares de vezes.
        foreach (array_keys($this->agendados) as $i) {
            $ag = $this->agendados[$i];
            $at = $ag['atividade'];
            $tds = $this->turmasDa($at);
            if (!in_array($at['professor_id'], $profs, true) && !array_intersect($tds, $turmas)) continue;

            $entry = ['inicio' => $ag['inicio'], 'fim' => $ag['fim']];
            $p = $at['professor_id']; $d = $ag['dia'];
            $this->removerEntrada($this->ocupacaoProfessor[$p][$d], $entry);
            foreach ($tds as $t) $this->removerEntrada($this->ocupacaoTurma[$t][$d], $entry);
            unset($this->agendados[$i]);

            $pref = $this->preferenciaProfessor($p, $d, $ag['inicio'], $ag['fim']) ?? 1;
            $total += $this->calcularScore($at, $d, $ag['inicio'], $ag['fim'], $ag['sala_id'], $pref, false);

            $this->ocupacaoProfessor[$p][$d][] = $entry;
            foreach ($tds as $t) $this->ocupacaoTurma[$t][$d][] = $this->entradaTurma($entry, $at, $t);
            $this->agendados[$i] = $ag;
        }
        foreach ($profs as $profId) {
            $total += $this->custoDiasProfessor($profId);
        }
        return $total;
    }

    /**
     * Distância entre dias que entra no custo do professor. Com "permite
     * lacunas" (cadastro), seg+qua custa o mesmo que seg+ter: ele continua
     * preferindo POUCOS dias, só não precisam ser seguidos.
     */
    private function distanciaDias(int $profId, int $dist): int
    {
        if ($dist > 1 && !empty($this->professores[$profId]['permite_lacunas'])) return 1;
        return $dist;
    }

    /**
     * Custo da semana de um professor, medido de uma vez (S7 em versão
     * global). Medir aula a aula não serve aqui: com duas aulas no mesmo dia,
     * uma "vê" a outra e o dia nunca conta como novo — mover o dia inteiro
     * de seg para ter pareceria não mudar nada.
     *   1 dia com 2+ aulas : compactar × 0.4 (empilhou tudo)
     *   2º dia             : preferencia_dia2 × distância ao 1º
     *   3º dia em diante   : compactar × distância ao dia mais próximo
     */
    private function custoDiasProfessor(int $profId): float
    {
        $dias = [];
        $qtd  = 0;
        foreach ($this->ocupacaoProfessor[$profId] ?? [] as $d => $ints) {
            if (empty($ints)) continue;
            $dias[] = (int)$d;
            $qtd   += count($ints);
        }
        sort($dias);
        $n = count($dias);
        if ($n === 0) return 0.0;
        if ($n === 1) return $qtd >= 2 ? $this->pesos['compactar_professor'] * 0.4 : 0.0;

        // Núcleo = par de dias mais próximos; os demais pagam a distância ao
        // dia mais próximo já contado.
        $melhor = null;
        for ($i = 0; $i + 1 < $n; $i++) {
            $gap = $dias[$i + 1] - $dias[$i];
            if ($melhor === null || $gap < $melhor[2]) $melhor = [$dias[$i], $dias[$i + 1], $gap];
        }
        $custo   = $this->pesos['preferencia_dia2'] * $this->distanciaDias($profId, $melhor[2]);
        $contados = [$melhor[0], $melhor[1]];
        $resto   = array_values(array_diff($dias, $contados));
        while ($resto) {
            $bestIdx = 0; $bestDist = PHP_INT_MAX;
            foreach ($resto as $idx => $d) {
                $dist = min(array_map(fn($c) => abs($c - $d), $contados));
                if ($dist < $bestDist) { $bestDist = $dist; $bestIdx = $idx; }
            }
            $custo     += $this->pesos['compactar_professor'] * $this->distanciaDias($profId, $bestDist);
            $contados[] = $resto[$bestIdx];
            unset($resto[$bestIdx]);
            $resto = array_values($resto);
        }
        return $custo;
    }

    /** Recoloca a atividade no melhor candidato do dia; false se não couber. */
    private function colocarNoDia(array $atividade, int $dia): bool
    {
        $cands = $this->gerarCandidatos($atividade, $dia);
        if (empty($cands)) return false;
        usort($cands, fn($x, $y) => $x['score'] <=> $y['score']);
        $this->atribuir($atividade, $cands[0]);
        return true;
    }

    /** Envolvidos de uma lista de agendados: [professores, turmas]. */
    private function envolvidos(array $ags): array
    {
        $profs = $turmas = [];
        foreach ($ags as $ag) {
            $profs[]  = $ag['atividade']['professor_id'];
            foreach ($this->turmasDa($ag['atividade']) as $t) $turmas[] = $t;
        }
        return [array_values(array_unique($profs)), array_values(array_unique($turmas))];
    }

    /**
     * Troca o dia de duas aulas da mesma turma. Se a troca sozinha não
     * melhorar, tenta completar com a mudança de um dia inteiro de um dos
     * professores envolvidos (ex.: a outra aula do professor que mudou de noite).
     */
    private function tentarTroca(array $a, array $b): bool
    {
        [$profs, $turmas] = $this->envolvidos([$a, $b]);
        $estado = $this->estado();

        $this->removerAgendado($a);
        $this->removerAgendado($b);
        if (!$this->colocarNoDia($a['atividade'], $b['dia'])
            || !$this->colocarNoDia($b['atividade'], $a['dia'])) {
            $this->restaurarEstado($estado);
            return false;
        }

        // O ajuste mexe em aulas de outras turmas: o custo de comparação
        // precisa incluir essas turmas também, antes e depois.
        $turmasProfs = $turmas;
        foreach ($this->agendados as $ag) {
            if (in_array($ag['atividade']['professor_id'], $profs, true)) {
                $turmasProfs[] = $ag['atividade']['turma_id'];
            }
        }
        $turmasProfs = array_values(array_unique($turmasProfs));

        $depoisTroca = $this->custoAfetados($profs, $turmasProfs);
        $antesAmplo  = $this->custoComEstado($estado, $profs, $turmasProfs);
        if ($depoisTroca < $antesAmplo - 0.001) return true;

        // Troca + ajuste: muda um dia inteiro de um dos professores envolvidos
        $aposTroca = $this->estado();
        foreach ($this->gruposProfessorDia() as $grupo) {
            if (!in_array($grupo[0]['atividade']['professor_id'], $profs, true)) continue;
            foreach ($this->diasDestino($grupo) as $dest) {
                if ($this->moverGrupo($grupo, $dest)
                    && $this->custoAfetados($profs, $turmasProfs) < $antesAmplo - 0.001) {
                    return true;
                }
                $this->restaurarEstado($aposTroca);
            }
        }

        $this->restaurarEstado($estado);
        return false;
    }

    /** Custo dos afetados num estado salvo, sem perder o estado atual. */
    private function custoComEstado(array $estado, array $profs, array $turmas): float
    {
        $atual = $this->estado();
        $this->restaurarEstado($estado);
        $custo = $this->custoAfetados($profs, $turmas);
        $this->restaurarEstado($atual);
        return $custo;
    }

    /** Dias do curso diferentes do dia do grupo. */
    private function diasDestino(array $grupo): array
    {
        $dia = $grupo[0]['dia'];
        return array_values(array_filter(
            $grupo[0]['atividade']['dias_semana'],
            fn($d) => (int)$d !== $dia && (int)$d >= 1 && (int)$d <= 5
        ));
    }

    /** Move todas as aulas do grupo (mesmo professor e dia) para $dest. */
    private function moverGrupo(array $grupo, int $dest): bool
    {
        foreach ($grupo as $ag) {
            if (!$this->removerAgendado($ag)) return false;
        }
        return $this->colocarTodosNoDia(array_column($grupo, 'atividade'), (int)$dest);
    }

    /**
     * Encaixa várias atividades no mesmo dia, voltando atrás quando o horário
     * escolhido para uma bloqueia as seguintes. Sem isso, a 1ª aula pegava o
     * melhor horário PARA ELA e a 2ª ficava sem lugar — o dia "não cabia" mesmo
     * cabendo (caso real: sexta do Rogério em 2027/1). Tenta os candidatos em
     * ordem de score, no máximo POR_AULA por atividade.
     */
    private function colocarTodosNoDia(array $atividades, int $dia, int $i = 0, ?int &$orcamento = null): bool
    {
        if ($i >= count($atividades)) return true;
        $POR_AULA = 8;
        $orcamento ??= 300;   // tentativas por encaixe: limita o pior caso (sem solução)

        $cands = $this->gerarCandidatos($atividades[$i], $dia);
        usort($cands, fn($x, $y) => $x['score'] <=> $y['score']);
        foreach (array_slice($cands, 0, $POR_AULA) as $c) {
            if (--$orcamento < 0) return false;
            $this->atribuir($atividades[$i], $c);
            if ($this->colocarTodosNoDia($atividades, $dia, $i + 1, $orcamento)) return true;
            $this->removerAtribuicao(count($this->agendados) - 1);
        }
        return false;
    }

    /**
     * Replaneja a semana inteira de um professor fora do alvo: tira todas as
     * aulas dele e tenta cada divisão delas entre DOIS DIAS SEGUIDOS
     * (2^n divisões × 4 pares), encaixando com colocarTodosNoDia(). Fica com a
     * de menor custo, se for melhor que a atual.
     *
     * Caso real (2027/1): Rogério em qua+qui+sex só chegava a qui+sex mexendo
     * nas 5 aulas ao mesmo tempo — nenhuma troca ou mudança de um dia só leva
     * até lá, e a solução era até mais barata que a atual.
     * Só para até MAX_AULAS aulas: o número de divisões dobra a cada aula.
     */
    private function tentarReplanejarSemana(int $profId): bool
    {
        $meus = $this->aulasDoProfessor($profId);
        if (count($meus) < 2) return false;

        [$profs, $turmas] = $this->envolvidos($meus);
        $antes  = $this->custoAfetados($profs, $turmas);
        $estado = $this->estado();

        $melhor = $this->melhorSemanaEmDoisDias($profId, $profs, $turmas);
        if ($melhor !== null && $melhor[0] < $antes - 0.001) {
            $this->restaurarEstado($melhor[1]);
            return true;
        }
        $this->restaurarEstado($estado);
        return false;
    }

    /**
     * Como tentarReplanejarSemana(), mas antes tira UMA aula de outro
     * professor numa turma do professor (as de posição fixa primeiro), e a
     * recoloca no melhor lugar depois. Caso real (2027/1): a Ed. Física da
     * 3º série como "última aula" na sexta fechava a tarde da turma, e o
     * Rogério só cabia em 2 dias com ela em outro dia. Aceita se o custo
     * conjunto (dos dois professores e das turmas) cair.
     */
    private function tentarReplanejarComDespejo(int $profId): bool
    {
        $MAX_DESPEJOS = 12;
        $meus = $this->aulasDoProfessor($profId);
        if (count($meus) < 2) return false;
        [, $turmasProf] = $this->envolvidos($meus);

        $alvos = array_values(array_filter(
            $this->agendados,
            fn($ag) => $ag['atividade']['professor_id'] !== $profId
                && in_array($ag['atividade']['turma_id'], $turmasProf, true)
        ));
        // Posição fixa primeiro: são as que mais travam o dia da turma
        usort($alvos, fn($x, $y) => (($y['atividade']['posicao_dia'] ?? 0) > 0) <=> (($x['atividade']['posicao_dia'] ?? 0) > 0));

        foreach (array_slice($alvos, 0, $MAX_DESPEJOS) as $x) {
            $profs  = array_values(array_unique([$profId, $x['atividade']['professor_id']]));
            $turmas = array_values(array_unique(array_merge($turmasProf, [$x['atividade']['turma_id']])));
            $antes  = $this->custoAfetados($profs, $turmas);
            $estado = $this->estado();

            if (!$this->removerAgendado($x)) continue;
            $melhor = $this->melhorSemanaEmDoisDias($profId, $profs, $turmas);
            if ($melhor === null) { $this->restaurarEstado($estado); continue; }
            $this->restaurarEstado($melhor[1]);

            $cands = $this->gerarCandidatos($x['atividade']);
            if (empty($cands)) { $this->restaurarEstado($estado); continue; }
            usort($cands, fn($c1, $c2) => $c1['score'] <=> $c2['score']);
            $this->atribuir($x['atividade'], $cands[0]);

            if ($this->custoAfetados($profs, $turmas) < $antes - 0.001) return true;
            $this->restaurarEstado($estado);
        }
        return false;
    }

    /** Aulas agendadas do professor. */
    private function aulasDoProfessor(int $profId): array
    {
        return array_values(array_filter(
            $this->agendados,
            fn($ag) => $ag['atividade']['professor_id'] === $profId
        ));
    }

    /**
     * Melhor divisão das aulas do professor entre dois dias seguidos (2^n
     * divisões × 4 pares, até MAX_AULAS aulas), no estado atual. Devolve
     * [custo, estado] ou null; o estado do gerador volta ao de entrada.
     */
    private function melhorSemanaEmDoisDias(int $profId, array $profs, array $turmas): ?array
    {
        $MAX_AULAS = 6;
        $meus = $this->aulasDoProfessor($profId);
        $n = count($meus);
        if ($n < 2 || $n > $MAX_AULAS) return null;

        $entrada = $this->estado();
        foreach ($meus as $ag) $this->removerAgendado($ag);
        $base = $this->estado();

        $melhor = null;
        foreach ([[1, 2], [2, 3], [3, 4], [4, 5]] as [$d1, $d2]) {
            // máscara 0 e a cheia = tudo num dia só: fora (mínimo de 2 dias)
            for ($mask = 1; $mask < (1 << $n) - 1; $mask++) {
                $this->restaurarEstado($base);
                $ok = true;
                foreach ([$d1 => 0, $d2 => 1] as $dia => $bit) {
                    $grupo = [];
                    for ($k = 0; $k < $n; $k++) {
                        if ((($mask >> $k) & 1) === $bit) $grupo[] = $meus[$k]['atividade'];
                    }
                    usort($grupo, fn($a, $b) => $b['duracao'] <=> $a['duracao']);
                    if (!$this->colocarTodosNoDia($grupo, $dia)) { $ok = false; break; }
                }
                if (!$ok) continue;
                $custo = $this->custoAfetados($profs, $turmas);
                if ($melhor === null || $custo < $melhor[0]) $melhor = [$custo, $this->estado()];
            }
        }
        $this->restaurarEstado($entrada);
        return $melhor;
    }

    private function tentarMoverGrupo(array $grupo): bool
    {
        [$profs, $turmas] = $this->envolvidos($grupo);
        $antes  = $this->custoAfetados($profs, $turmas);
        $estado = $this->estado();

        foreach ($this->diasDestino($grupo) as $dest) {
            if ($this->moverGrupo($grupo, (int)$dest)
                && $this->custoAfetados($profs, $turmas) < $antes - 0.001) {
                return true;
            }
            $this->restaurarEstado($estado);
        }
        return false;
    }

    /**
     * Garante o mínimo de 2 dias de aula para professores com 2+ atividades:
     * se tudo caiu num único dia, move uma atividade para outro dia.
     */
    private function garantirDoisDias(): void
    {
        $porProf = [];
        foreach ($this->agendados as $ag) {
            $porProf[$ag['atividade']['professor_id']][] = $ag;
        }

        foreach ($porProf as $ags) {
            if (count($ags) < 2) continue; // com 1 atividade não há o que dividir
            $dias = array_unique(array_column($ags, 'dia'));
            if (count($dias) >= 2) continue;
            $diaUnico = reset($dias);

            // Move a primeira atividade que tiver candidato válido em outro dia
            foreach ($ags as $ag) {
                if (!$this->removerAgendado($ag)) continue;

                $candidatos = array_values(array_filter(
                    $this->gerarCandidatos($ag['atividade']),
                    fn($c) => $c['dia'] !== $diaUnico
                ));
                if (!empty($candidatos)) {
                    usort($candidatos, fn($a, $b) => $a['score'] <=> $b['score']);
                    $this->atribuir($ag['atividade'], $candidatos[0]);
                    break; // professor agora tem 2 dias
                }

                $this->restaurarAtribuicao($ag);
            }
        }
    }

    /** Localiza um agendamento pelo valor e o remove (lista muda de ordem). */
    private function removerAgendado(array $ag): bool
    {
        foreach ($this->agendados as $i => $cand) {
            if ($cand == $ag) {
                $this->removerAtribuicao($i);
                return true;
            }
        }
        return false;
    }

    private function removerAtribuicao(int $agendadoIdx): void
    {
        $ag = $this->agendados[$agendadoIdx];
        $entry = ['inicio' => $ag['inicio'], 'fim' => $ag['fim']];

        $profId  = $ag['atividade']['professor_id'];
        $dia     = $ag['dia'];

        $this->ocupacaoProfessor[$profId][$dia]  ??= [];
        $this->removerEntrada($this->ocupacaoProfessor[$profId][$dia], $entry);
        foreach ($this->turmasDa($ag['atividade']) as $turmaId) {
            $this->ocupacaoTurma[$turmaId][$dia] ??= [];
            $this->removerEntrada($this->ocupacaoTurma[$turmaId][$dia], $entry);
        }
        if ($ag['sala_id']) {
            $this->ocupacaoSala[$ag['sala_id']][$dia] ??= [];
            $this->removerEntrada($this->ocupacaoSala[$ag['sala_id']][$dia], $entry);
        }
        unset($this->agendados[$agendadoIdx]);
        $this->agendados = array_values($this->agendados);
    }

    private function restaurarAtribuicao(array $ag): void
    {
        $entry = ['inicio' => $ag['inicio'], 'fim' => $ag['fim']];
        $this->ocupacaoProfessor[$ag['atividade']['professor_id']][$ag['dia']][] = $entry;
        foreach ($this->turmasDa($ag['atividade']) as $t) {
            $this->ocupacaoTurma[$t][$ag['dia']][] = $this->entradaTurma($entry, $ag['atividade'], $t);
        }
        if ($ag['sala_id']) {
            $this->ocupacaoSala[$ag['sala_id']][$ag['dia']][] = $entry;
        }
        $this->agendados[] = $ag;
    }

    private function removerEntrada(array &$lista, array $entry): void
    {
        foreach ($lista as $k => $item) {
            if ($item['inicio'] === $entry['inicio'] && $item['fim'] === $entry['fim']) {
                unset($lista[$k]);
                $lista = array_values($lista);
                return;
            }
        }
    }

    // ──────────────────────────────────────────────────────────────
    // PONTUAÇÃO SOFT
    // ──────────────────────────────────────────────────────────────
    private function calcularScore(array $atividade, int $dia, int $inicio, int $fim, ?int $salaId, int $pref = 1, bool $comDias = true): float
    {
        $score = 0.0;

        // S0: turno marcado com "?" — usar só quando não houver verde viável.
        if ($pref === 2) $score += $this->pesos['turno_reserva'];

        // S1: Minimizar janelas do professor
        $intervsProfDia = $this->ocupacaoProfessor[$atividade['professor_id']][$dia] ?? [];
        $newInterval    = ['inicio' => $inicio, 'fim' => $fim];
        $allIntervals   = array_merge($intervsProfDia, [$newInterval]);
        $janelaAtual    = TimeHelper::calcularJanelas($allIntervals);
        $janelaAntes    = TimeHelper::calcularJanelas($intervsProfDia);
        $score += ($janelaAtual - $janelaAntes) * $this->pesos['janela_professor'];

        // S2: Minimizar janelas da turma
        $intervsTurmaDia = $this->ocupacaoTurma[$atividade['turma_id']][$dia] ?? [];
        $allTurma        = array_merge($intervsTurmaDia, [$newInterval]);
        $janelaTurmaNova = TimeHelper::calcularJanelas($allTurma);
        $janelaTurmaAntes= TimeHelper::calcularJanelas($intervsTurmaDia);
        $score += ($janelaTurmaNova - $janelaTurmaAntes) * $this->pesos['janela_turma'];

        // S3: Evitar mesma disciplina no mesmo dia (distribuir na semana)
        $mesmaDisciplinaDia = $this->disciplinaNesteDia(
            $atividade['disciplina_id'], $atividade['turma_id'], $dia
        );
        if ($mesmaDisciplinaDia) {
            $score += $this->pesos['agrupa_disciplina'] * 1000;
        }

        // S4: Distribuição semanal da turma (evitar sobrecarregar um dia)
        $cargaTurmaDia = TimeHelper::totalMinutosDia($intervsTurmaDia);
        $score += $cargaTurmaDia * $this->pesos['distribuicao_semana'];

        // S5: Evitar horários extremos (penalizar início muito cedo ou muito tarde).
        // Trocar a direção deste desempate (ex.: "começar cedo no turno") muda o
        // caminho do guloso inteiro e piorou tudo na simulação de dez/2026 (médio
        // 20→26 aulas à tarde, professores com 3 dias). O 1º tempo vago é tratado
        // à parte, em puxarParaInicioDoTurno().
        $turnoMeio = ($atividade['turno_inicio'] + $atividade['turno_fim']) / 2;
        $distCentro = abs($inicio - $turnoMeio);
        $score += $distCentro * $this->pesos['horario_extremo'];

        // S6: Balancear carga diária do professor
        $cargaProfDia = TimeHelper::totalMinutosDia($intervsProfDia);
        $score += $cargaProfDia * $this->pesos['balancear_professor'];

        // S8: aulas em turno "evitar" da turma (por aula, não por encontro:
        // um bloco de 3 aulas na tarde pesa 3×).
        $amarelas = $this->aulasEmTurnoEvitar($atividade, $dia, $inicio, $fim);
        if ($amarelas) $score += $amarelas * $this->pesos['turno_evitar_turma'];

        // S9: encontro que atravessa o almoço/jantar (intervalo entre turnos)
        if ($this->atravessaIntervaloEntreTurnos($atividade['curso_id'], $dia, $inicio, $fim)) {
            $score += $this->pesos['atravessar_almoco'];
        }

        // S10: vão de progressão parcial na turma vinculada (meio/ponta do turno)
        $score += $this->custoVaoProgressao($atividade, $dia, $inicio, $fim);

        // S7 fica de fora quando o custo dos dias é medido no professor
        // inteiro (custoDiasProfessor), nos movimentos compostos.
        if (!$comDias) return $score;

        // S7: Compactar a semana do professor em torno de 2 dias:
        //  - abrir o 2º dia é desejável (mínimo de 2 dias por professor);
        //  - do 3º dia em diante, penalidade forte proporcional à distância.
        $diasProf = [];
        foreach ($this->ocupacaoProfessor[$atividade['professor_id']] ?? [] as $d => $ints) {
            if (!empty($ints)) $diasProf[] = $d;
        }
        $nDias   = count($diasProf);
        $diaNovo = !in_array($dia, $diasProf, true);

        if ($nDias === 1) {
            if ($diaNovo) {
                // Preferência por abrir o 2º dia perto do 1º (evita seg+sex)
                $distMin = $this->distanciaDias($atividade['professor_id'], min(array_map(fn($d) => abs($d - $dia), $diasProf)));
                $score += $this->pesos['preferencia_dia2'] * $distMin;
            } else {
                // Empilhar tudo num único dia: empurra para abrir o 2º dia
                $score += $this->pesos['compactar_professor'] * 0.4;
            }
        } elseif ($nDias >= 2 && $diaNovo) {
            $distMin = $this->distanciaDias($atividade['professor_id'], min(array_map(fn($d) => abs($d - $dia), $diasProf)));
            $score += $this->pesos['compactar_professor'] * $distMin;
        }

        return $score;
    }

    // ──────────────────────────────────────────────────────────────
    // HELPERS DE RESTRIÇÕES
    // ──────────────────────────────────────────────────────────────
    private function salasCompativeis(array $atividade): array
    {
        $disciplinaId = $atividade['disciplina_id'] ?? 0;
        if (isset($this->salasPorDisciplina[$disciplinaId])) {
            $salaId = $this->salasPorDisciplina[$disciplinaId];
            return isset($this->salas[$salaId]) ? [$this->salas[$salaId]] : [];
        }
        return array_values(array_filter($this->salas, fn($s) => (bool)$s['ativo']));
    }

    /**
     * Turma da atividade + as que também assistem a ela (progressão parcial):
     * a aula ocupa a agenda de todas. Regra dura — vale em todas as fases,
     * porque toda a ocupação passa por atribuir()/removerAtribuicao().
     */
    private function turmasDa(array $atividade): array
    {
        return empty($atividade['turmas_extra'])
            ? [$atividade['turma_id']]
            : array_merge([$atividade['turma_id']], $atividade['turmas_extra']);
    }

    /**
     * S10 — quanto esta aula PIORA os vãos de progressão (com ela − sem ela):
     *  - aula própria da turma: pode pôr um vão de progressão dela na ponta ou
     *    no meio do turno;
     *  - aula com turmas vinculadas: é o próprio vão na agenda de cada uma.
     * Ideal = a turma vinculada sem nenhuma aula própria naquele turno do dia.
     */
    private function custoVaoProgressao(array $atividade, int $dia, int $inicio, int $fim): float
    {
        $nova  = ['inicio' => $inicio, 'fim' => $fim];
        $custo = 0.0;

        // a) aula própria da turma, perto de vãos de progressão já agendados
        $ocp = $this->ocupacaoTurma[$atividade['turma_id']][$dia] ?? [];
        $vaos = array_filter($ocp, fn($e) => !empty($e['extra']));
        if ($vaos) {
            $proprias = array_filter($ocp, fn($e) => empty($e['extra']));
            $custo += $this->penalVaos($vaos, array_merge($proprias, [$nova]))
                    - $this->penalVaos($vaos, $proprias);
        }

        // b) a aula é o vão de progressão em cada turma vinculada
        foreach ($atividade['turmas_extra'] ?? [] as $tx) {
            $ocpX = $this->ocupacaoTurma[$tx][$dia] ?? [];
            $proprias = array_filter($ocpX, fn($e) => empty($e['extra']));
            $custo += $this->penalVaos([$nova], $proprias);
            // Turma vinculada com lacuna: a progressão deve cair dentro dela
            if ($this->lacunasDaTurma($tx) && !$this->dentroDeLacuna($tx, $dia, $inicio, $fim)) {
                $custo += $this->pesos['progressao_fora_lacuna'];
            }
        }
        return $custo;
    }

    /**
     * Turnos bloqueados da turma DENTRO do expediente do curso dela (dias e
     * horário do curso): [dia][turno] = true. O noturno do médio, por
     * exemplo, não conta — o curso nem funciona à noite.
     */
    private function lacunasDaTurma(int $turmaId): array
    {
        if (array_key_exists($turmaId, $this->cacheLacunas)) return $this->cacheLacunas[$turmaId];
        $cursoId = (int)(Database::fetchValue("SELECT curso_id FROM turmas WHERE id = ?", [$turmaId]) ?: 0);
        $curso   = $this->cursos[$cursoId] ?? null;
        $r = [];
        if ($curso) {
            $ini  = TimeHelper::toMinutes($curso['turno_inicio']);
            $fim  = TimeHelper::toMinutes($curso['turno_fim']);
            $dias = $curso['dias_semana'];   // carregarDados() já decodifica o JSON
            $dias = array_map('intval', is_array($dias) ? $dias : (json_decode((string)$dias, true) ?: []));
            foreach ($dias as $d) {
                foreach ($this->turnos as $k => $t) {
                    if ($t['inicio'] >= $fim || $t['fim'] <= $ini) continue;   // fora do horário do curso
                    if (empty($this->disponibilidadeTurma[$turmaId][$d][$k])) $r[$d][$k] = true;
                }
            }
        }
        return $this->cacheLacunas[$turmaId] = $r;
    }

    /** A aula [inicio,fim) cai inteira em turnos bloqueados (lacuna) da turma? */
    private function dentroDeLacuna(int $turmaId, int $dia, int $inicio, int $fim): bool
    {
        $lac = $this->lacunasDaTurma($turmaId)[$dia] ?? [];
        if (!$lac) return false;
        foreach ($this->turnos as $k => $t) {
            if ($inicio >= $t['fim'] || $fim <= $t['inicio']) continue;
            if (empty($lac[$k])) return false;
        }
        return true;
    }

    /** Soma, por vão: meio (aula própria antes E depois no turno), ponta (só de um lado) ou 0. */
    private function penalVaos(array $vaos, array $proprias): float
    {
        $total = 0.0;
        foreach ($vaos as $v) {
            $t = $this->turnoDoMinuto($v['inicio']);
            if ($t === null) continue;
            $antes = $depois = false;
            foreach ($proprias as $p) {
                if ($p['inicio'] < $t['inicio'] || $p['inicio'] >= $t['fim']) continue;  // outro turno
                if ($p['fim'] <= $v['inicio']) $antes = true;
                elseif ($p['inicio'] >= $v['fim']) $depois = true;
            }
            if ($antes && $depois)    $total += $this->pesos['progressao_meio'];
            elseif ($antes || $depois) $total += $this->pesos['progressao_ponta'];
        }
        return $total;
    }

    /**
     * Entrada de ocupação da turma. Na turma VINCULADA (progressão parcial) ela
     * leva 'extra' => true: ocupa a agenda (regra dura), mas para a turma é um
     * vão — custoVaoProgressao() precisa distinguir. removerEntrada() compara
     * só início/fim, então a marca não atrapalha a remoção.
     */
    private function entradaTurma(array $entry, array $atividade, int $turmaId): array
    {
        return $turmaId === $atividade['turma_id'] ? $entry : $entry + ['extra' => true];
    }

    /** Turmas vinculadas que assistem ao k-ésimo encontro da disciplina. */
    private function turmasExtraDoEncontro(array $extras, int $turmaPropria, int $k): array
    {
        $r = [];
        foreach ($extras as $tid => $n) {
            if ($tid !== $turmaPropria && ($n === null || $k <= $n)) $r[] = $tid;
        }
        return $r;
    }

    private function getOcupadoCombinado(int $profId, array $turmaIds, ?int $salaId, int $dia): array
    {
        $ocp = $this->ocupacaoProfessor[$profId][$dia] ?? [];
        foreach ($turmaIds as $t) {
            $ocp = array_merge($ocp, $this->ocupacaoTurma[$t][$dia] ?? []);
        }
        if ($salaId !== null) {
            $ocp = array_merge($ocp, $this->ocupacaoSala[$salaId][$dia] ?? []);
        }
        return $ocp;
    }

    /**
     * Passe final: a PRIMEIRA aula da turma num turno (manhã/tarde/noite) que
     * começa depois do 1º tempo é puxada para mais cedo no MESMO dia, se couber
     * e não piorar nenhum outro critério (custo medido sem o S5, que é o que
     * prefere o meio do período). Caso real: Projeto Integrador II do noturno
     * (Técnico em Manutenção) sempre às 19:45, com 19:00 vago — janela_turma só
     * conta buraco ENTRE aulas, e o S5 desempatava a favor das 19:45.
     * Mesmo dia = dias do professor intactos.
     */
    private function puxarParaInicioDoTurno(): void
    {
        $pesoS5 = $this->pesos['horario_extremo'];
        $this->pesos['horario_extremo'] = 0.0;
        $puxadas = 0;

        foreach (array_values($this->agendados) as $ag) {
            $turno = $this->turnoDoMinuto($ag['inicio']);
            if ($turno === null) continue;

            // Só a primeira aula da turma naquele turno do dia
            $primeira = true;
            foreach ($this->agendados as $outra) {
                if ($outra['dia'] === $ag['dia']
                    && $outra['atividade']['turma_id'] === $ag['atividade']['turma_id']
                    && $outra['inicio'] < $ag['inicio']
                    && $outra['inicio'] >= $turno['inicio']) { $primeira = false; break; }
            }
            if (!$primeira) continue;

            [$profs, $turmas] = $this->envolvidos([$ag]);
            $antes  = $this->custoAfetados($profs, $turmas);
            $estado = $this->estado();
            if (!$this->removerAgendado($ag)) continue;

            $cands = array_values(array_filter(
                $this->gerarCandidatos($ag['atividade'], $ag['dia']),
                fn($c) => $c['inicio'] < $ag['inicio'] && $c['inicio'] >= $turno['inicio']
            ));
            usort($cands, fn($x, $y) => $x['inicio'] <=> $y['inicio'] ?: $x['score'] <=> $y['score']);

            $semAula = $this->estado();
            $ok = false;
            foreach ($cands as $c) {
                $this->restaurarEstado($semAula);
                $this->atribuir($ag['atividade'], $c);
                if ($this->custoAfetados($profs, $turmas) <= $antes + 0.001) { $ok = true; break; }
            }
            if ($ok) { $puxadas++; continue; }
            $this->restaurarEstado($estado);
        }

        $this->pesos['horario_extremo'] = $pesoS5;
        if ($puxadas) $this->log("Aulas puxadas para o 1º tempo do turno: {$puxadas}");
    }

    /** Turno (faixa da tabela `turnos`) que contém o minuto, ou null. */
    private function turnoDoMinuto(int $min): ?array
    {
        foreach ($this->turnos as $t) {
            if ($min >= $t['inicio'] && $min < $t['fim']) return $t;
        }
        return null;
    }

    /**
     * A turma tem aula em TODOS os turnos que a aula [inicio,fim) atravessa?
     * Ausência de linha = turno bloqueado (lacuna da turma), mesma convenção da
     * disponibilidade do professor.
     */
    private function turmaLiberada(int $turmaId, int $dia, int $inicio, int $fim): bool
    {
        $doDia = $this->disponibilidadeTurma[$turmaId][$dia] ?? [];
        if (empty($doDia)) return false;

        $tocou = false;
        foreach ($this->turnos as $chave => $t) {
            if ($inicio >= $t['fim'] || $fim <= $t['inicio']) continue;
            if (empty($doDia[$chave])) return false;
            $tocou = true;
        }

        return $tocou;   // fora de qualquer turno = fora do expediente
    }

    /**
     * Quantas aulas (slots da malha) do encontro caem num turno "evitar" da
     * turma. O slot pertence ao turno que contém o seu início.
     */
    private function aulasEmTurnoEvitar(array $atividade, int $dia, int $inicio, int $fim): int
    {
        $doDia = $this->disponibilidadeTurma[$atividade['turma_id']][$dia] ?? [];
        if (!in_array(2, $doDia, true)) return 0;

        $n = 0;
        foreach ($this->slotsAula($atividade['curso_id'], $dia) as $s) {
            if ($s['inicio'] < $inicio || $s['fim'] > $fim) continue;
            foreach ($this->turnos as $chave => $t) {
                if ($s['inicio'] >= $t['inicio'] && $s['inicio'] < $t['fim']) {
                    if (($doDia[$chave] ?? 0) === 2) $n++;
                    break;
                }
            }
        }
        return $n;
    }

    /**
     * O encontro engloba um intervalo do curso que contém a passagem de um
     * turno para o outro (ex.: almoço 11:50–13:30 contém 12:30)? Intervalo
     * curto DENTRO de um turno (recreio) não conta.
     */
    private function atravessaIntervaloEntreTurnos(int $cursoId, int $dia, int $inicio, int $fim): bool
    {
        $fronteiras = [];
        $primeiro   = min(array_column($this->turnos, 'inicio') ?: [0]);
        foreach ($this->turnos as $t) {
            if ($t['inicio'] > $primeiro) $fronteiras[] = $t['inicio'];
        }
        foreach ($this->intervalos[$cursoId][$dia] ?? [] as $iv) {
            if ($iv['inicio'] < $inicio || $iv['fim'] > $fim) continue;   // não está dentro do encontro
            foreach ($fronteiras as $f) {
                if ($f >= $iv['inicio'] && $f <= $iv['fim']) return true;
            }
        }
        return false;
    }

    /**
     * Regra dura de posição no dia (disciplinas.posicao_dia), nos dois sentidos:
     *  - a própria atividade é "primeira": nenhuma aula da turma pode começar
     *    antes dela no dia; "última": nenhuma pode começar depois do fim dela;
     *  - uma atividade comum não pode cair antes de uma "primeira" já agendada
     *    nem depois de uma "última" já agendada.
     * Com isso a ordem de agendamento não importa. Duas "últimas" da mesma
     * turma nunca dividem um dia (cada uma exigiria vir depois da outra).
     */
    private function violaPosicaoNoDia(array $atividade, int $dia, int $inicio, int $fim): bool
    {
        $pos = $atividade['posicao_dia'] ?? 0;
        foreach ($this->agendados as $ag) {
            if ($ag['dia'] !== $dia || $ag['atividade']['turma_id'] !== $atividade['turma_id']) continue;
            $outra = $ag['atividade']['posicao_dia'] ?? 0;

            if ($pos === 1 && $ag['inicio'] < $inicio) return true;    // algo antes da "primeira"
            if ($pos === 2 && $ag['inicio'] >= $fim) return true;      // algo depois da "última"
            if ($outra === 1 && $inicio < $ag['inicio']) return true;  // eu antes de uma "primeira"
            if ($outra === 2 && $inicio >= $ag['fim']) return true;    // eu depois de uma "última"
        }
        return false;
    }

    /**
     * O professor da atividade já tem, neste dia, aula de OUTRA disciplina
     * na mesma turma?
     */
    private function professorTemOutraDisciplinaNaTurma(array $atividade, int $dia): bool
    {
        foreach ($this->agendados as $ag) {
            $o = $ag['atividade'];
            if ($ag['dia'] === $dia
                && $o['professor_id'] === $atividade['professor_id']
                && $o['turma_id'] === $atividade['turma_id']
                && $o['disciplina_id'] !== $atividade['disciplina_id']) {
                return true;
            }
        }
        return false;
    }

    private function professorDisponivelDia(int $profId, int $dia): bool
    {
        return isset($this->disponibilidade[$profId][$dia])
            && !empty($this->disponibilidade[$profId][$dia]);
    }

    /**
     * Preferência do professor para uma aula [inicio,fim) num dia:
     *   null = indisponível  |  1 = turno verde  |  2 = turno "só se precisar".
     *
     * A aula pode atravessar turnos (ex.: 6 aulas seguidas). Nesse caso TODOS os
     * turnos tocados precisam estar liberados, e basta um deles ser amarelo para
     * a aula inteira contar como amarela.
     */
    private function preferenciaProfessor(int $profId, int $dia, int $inicio, int $fim): ?int
    {
        $doDia = $this->disponibilidade[$profId][$dia] ?? [];
        if (empty($doDia)) return null;

        $pref  = 1;
        $tocou = false;

        foreach ($this->turnos as $chave => $t) {
            if ($inicio >= $t['fim'] || $fim <= $t['inicio']) continue;  // não toca este turno

            $estado = $doDia[$chave] ?? 0;
            if ($estado === 0) return null;      // invade turno bloqueado
            if ($estado === 2) $pref = 2;
            $tocou = true;
        }

        // Fora de qualquer turno configurado = fora do expediente.
        return $tocou ? $pref : null;
    }

    private function cargaDiariaProfessor(int $profId, int $dia): int
    {
        return TimeHelper::totalMinutosDia($this->ocupacaoProfessor[$profId][$dia] ?? []);
    }

    private function cargaSemanalProfessor(int $profId): int
    {
        $total = 0;
        foreach ($this->ocupacaoProfessor[$profId] ?? [] as $diaIntervals) {
            $total += TimeHelper::totalMinutosDia($diaIntervals);
        }
        return $total;
    }

    private function disciplinaNesteDia(int $disciplinaId, int $turmaId, int $dia): bool
    {
        foreach ($this->agendados as $ag) {
            if ($ag['atividade']['disciplina_id'] === $disciplinaId
                && $ag['atividade']['turma_id'] === $turmaId
                && $ag['dia'] === $dia
            ) {
                return true;
            }
        }
        return false;
    }

    // ──────────────────────────────────────────────────────────────
    // PERSISTÊNCIA
    // ──────────────────────────────────────────────────────────────
    private function salvar(int $total): array
    {
        $agendados = count($this->agendados);
        $falhas    = count($this->falhas);
        $status    = $falhas === 0 ? 'concluido' : ($agendados > 0 ? 'parcial' : 'erro');

        // Monta log de conflitos
        $logLines = [];
        foreach ($this->falhas as $f) {
            $logLines[] = "NÃO AGENDADO: {$f['disciplina_nome']} (Turma ID {$f['turma_id']}, Encontro {$f['encontro_num']}) — enviado ao limbo";
        }

        Database::query(
            "UPDATE geracoes SET status=?, total_atividades=?, atividades_agendadas=?,
             atividades_falhas=?, log=?, finished_at=?
             WHERE id=?",
            [$status, $total, $agendados, $falhas, implode("\n", $logLines), date('Y-m-d H:i:s'), $this->geracaoId]
        );

        if ($agendados > 0 || $falhas > 0) {
            Database::beginTransaction();
            try {
                Database::query("DELETE FROM horarios WHERE geracao_id = ?", [$this->geracaoId]);

                $stmt = Database::getInstance()->prepare(
                    "INSERT INTO horarios
                     (geracao_id, disciplina_id, turma_id, professor_id, sala_id, dia_semana, hora_inicio, hora_fim)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
                );

                foreach ($this->agendados as $ag) {
                    $stmt->execute([
                        $this->geracaoId,
                        $ag['atividade']['disciplina_id'],
                        $ag['atividade']['turma_id'],
                        $ag['atividade']['professor_id'],
                        $ag['sala_id'],
                        $ag['dia'],
                        TimeHelper::toHms(TimeHelper::fromMinutes($ag['inicio'])),
                        TimeHelper::toHms(TimeHelper::fromMinutes($ag['fim'])),
                    ]);
                }

                // Falhas vão para o limbo (dia_semana = 0) para ajuste manual
                foreach ($this->falhas as $f) {
                    $stmt->execute([
                        $this->geracaoId,
                        $f['disciplina_id'],
                        $f['turma_id'],
                        $f['professor_id'],
                        $this->salasPorDisciplina[$f['disciplina_id']] ?? null,
                        0,
                        TimeHelper::toHms(TimeHelper::fromMinutes($f['turno_inicio'])),
                        TimeHelper::toHms(TimeHelper::fromMinutes($f['turno_inicio'] + $f['duracao'])),
                    ]);
                }

                Database::commit();
            } catch (\Throwable $e) {
                Database::rollback();
                throw $e;
            }
        }

        return [
            'geracao_id'          => $this->geracaoId,
            'status'              => $status,
            'total_atividades'    => $total,
            'atividades_agendadas'=> $agendados,
            'atividades_falhas'   => $falhas,
            'conflitos'           => $this->formatarConflitos(),
        ];
    }

    private function formatarConflitos(): array
    {
        return array_map(fn($f) => [
            'disciplina' => $f['disciplina_nome'],
            'turma_id'   => $f['turma_id'],
            'encontro'   => $f['encontro_num'],
            'motivo'     => 'Nenhum horário válido encontrado para este encontro.',
        ], $this->falhas);
    }

    private function log(string $msg): void
    {
        // Poderia persistir em arquivo/banco; por ora apenas registra internamente
    }
}
