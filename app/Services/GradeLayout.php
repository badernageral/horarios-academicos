<?php

namespace App\Services;

use App\Core\Database;

/**
 * Monta a malha visual da grade (slots do turno + posicionamento dos blocos).
 *
 * Fonte única de verdade do layout: a tela (`horarios/grade.php`) e a
 * exportação em PDF (`PdfExporter`) consomem exatamente a mesma estrutura,
 * para que o papel reproduza o que se vê no navegador.
 */
class GradeLayout
{
    /**
     * @param  array $todosHorarios  Saída de Horario::porGeracao() (inclui limbo)
     * @return array  [turma_id => [curso_nome, turma_nome, duracao, slots,
     *                              num_slots, grid, skip, limbo]]
     */
    /**
     * Malha POR SALA, para conferir o ensalamento.
     *
     * Não dá para reusar montar(): lá o turno e a duração da aula vêm do CURSO
     * da turma, e uma sala recebe turmas de cursos diferentes. Aqui o eixo de
     * tempo é derivado dos próprios horários: todas as bordas (início e fim)
     * viram uma régua compartilhada por TODAS as salas, para que os blocos
     * fiquem comparáveis lado a lado.
     *
     * @param  array $horarios  Saída de Horario::porGeracao()
     * @return array [sala_id => ['nome','linhas'=>[['ini','fim']],'grid'=>[dia][linha]]]
     */
    public static function montarPorSala(array $horarios): array
    {
        // 1. Só aulas com horário (limbo não ocupa sala)
        $aulas = array_values(array_filter(
            $horarios,
            fn($h) => (int)$h['dia_semana'] >= 1 && (int)$h['dia_semana'] <= 5
        ));
        if (!$aulas) return [];

        // 2. Régua de tempo: bordas distintas de todas as aulas
        $bordas = [];
        foreach ($aulas as $h) {
            $bordas[TimeHelper::toMinutes($h['hora_inicio'])] = true;
            $bordas[TimeHelper::toMinutes($h['hora_fim'])]    = true;
        }
        $bordas = array_keys($bordas);
        sort($bordas);

        $linhas = [];
        for ($i = 0; $i + 1 < count($bordas); $i++) {
            $linhas[] = ['ini' => $bordas[$i], 'fim' => $bordas[$i + 1]];
        }
        if (!$linhas) return [];

        // 3. Distribui as aulas nas salas
        $salas = [];
        foreach ($aulas as $h) {
            $sid  = $h['sala_id'] !== null ? (int)$h['sala_id'] : 0;
            $nome = $sid === 0 ? 'Sem sala definida' : ($h['sala_nome'] ?: 'Sala ' . $sid);

            if (!isset($salas[$sid])) {
                $salas[$sid] = [
                    'id'   => $sid,
                    'nome' => $nome,
                    'grid' => array_fill(1, 5, array_fill(0, count($linhas), null)),
                ];
            }

            $dia = (int)$h['dia_semana'];
            $ini = TimeHelper::toMinutes($h['hora_inicio']);
            $fim = TimeHelper::toMinutes($h['hora_fim']);

            // Uma aula ocupa todas as linhas que ela cobre — mesma decisão da
            // grade por turma: um bloco por linha, sem rowspan.
            foreach ($linhas as $idx => $l) {
                if ($l['ini'] >= $ini && $l['fim'] <= $fim) {
                    $salas[$sid]['grid'][$dia][$idx] = $h;
                }
            }
        }

        // "Sem sala" por último; as demais por nome
        uasort($salas, function ($a, $b) {
            if ($a['id'] === 0) return 1;
            if ($b['id'] === 0) return -1;
            return strcasecmp($a['nome'], $b['nome']);
        });

        foreach ($salas as &$s) { $s['linhas'] = $linhas; }
        unset($s);

        return $salas;
    }

    /**
     * Semana de UM professor numa tabela só, atravessando cursos.
     *
     * Reaproveita os blocos de montar() (um por tempo de aula, na malha de cada
     * curso) e devolve posições em minutos: as malhas dos cursos não coincidem,
     * então não há linhas comuns a todas as aulas.
     *
     * @param  array $horarios  Aulas do professor (Horario::porGeracao() filtrado)
     * @param  array $grade     montar($horarios)
     * @return array|null  ['nome','ini','fim','turmas'=>[id=>nome],'limbo',
     *                      'dias'=>[dia=>[['ini','fim','h','faixa','faixas']]],
     *                      'intervalos'=>[dia=>[['ini','fim']]]]
     */
    public static function montarPorProfessor(array $horarios, array $grade): ?array
    {
        if (!$horarios) return null;

        $dias   = array_fill(1, 5, []);
        $limbo  = $turmas = $naMalha = [];

        foreach ($grade as $row) {
            foreach ($row['grid'] as $dia => $celulas) {
                foreach (array_filter($celulas) as $h) {
                    $dias[$dia][] = ['ini' => $h['slot_ini'], 'fim' => $h['slot_fim'], 'h' => $h];
                    $naMalha[$h['id']] = true;
                }
            }
        }
        foreach ($horarios as $h) {
            $turmas[(int)$h['turma_id']] = $h['curso_nome'] . ' – ' . $h['turma_nome'];
            $dia = (int)$h['dia_semana'];
            if ($dia < 1) {
                $limbo[] = $h;
            } elseif ($dia <= 5 && !isset($naMalha[$h['id']])) {
                // Hora fora da malha do curso (ex.: turno alterado depois da
                // geração): entra inteira, para nenhuma aula sumir da semana.
                $dias[$dia][] = [
                    'ini' => TimeHelper::toMinutes($h['hora_inicio']),
                    'fim' => TimeHelper::toMinutes($h['hora_fim']),
                    'h'   => $h,
                ];
            }
        }

        // Aulas simultâneas (conflito) ficam lado a lado em vez de sobrepostas
        foreach ($dias as &$blocos) {
            usort($blocos, fn($a, $b) => $a['ini'] <=> $b['ini']);
            $grupo = $fins = [];
            $fechar = function () use (&$blocos, &$grupo, &$fins): void {
                foreach ($grupo as $i) $blocos[$i]['faixas'] = count($fins);
                $grupo = $fins = [];
            };
            foreach (array_keys($blocos) as $i) {
                if ($fins && $blocos[$i]['ini'] >= max($fins)) $fechar();
                $faixa = 0;
                while (isset($fins[$faixa]) && $fins[$faixa] > $blocos[$i]['ini']) $faixa++;
                $fins[$faixa]         = $blocos[$i]['fim'];
                $blocos[$i]['faixa']  = $faixa;
                $grupo[]              = $i;
            }
            $fechar();
            unset($fechar);
        }
        unset($blocos);

        // Eixo: só o trecho usado na semana, em horas cheias
        $todos = array_merge(...array_values($dias));
        $ini   = $todos ? intdiv(min(array_column($todos, 'ini')), 60) * 60 : 0;
        $fim   = $todos ? (int)ceil(max(array_column($todos, 'fim')) / 60) * 60 : 0;

        // Intervalos: só os que DIVIDEM uma disciplina (ela termina quando o
        // intervalo começa e continua quando ele acaba), no dia em que isso ocorre.
        $porCurso   = self::intervalosPorCurso();
        $intervalos = array_fill(1, 5, []);
        foreach ($dias as $dia => $blocos) {
            foreach ($blocos as $a) {
                foreach ($porCurso[$a['h']['curso_id']] ?? [] as $iv) {
                    if ($a['fim'] !== $iv['inicio']) continue;
                    foreach ($blocos as $b) {
                        if ($b['ini'] === $iv['fim'] && $b['h']['disciplina_id'] === $a['h']['disciplina_id']) {
                            $intervalos[$dia][] = ['ini' => $iv['inicio'], 'fim' => $iv['fim']];
                            break;
                        }
                    }
                }
            }
        }

        return [
            'nome'   => $horarios[0]['professor_nome'],
            'ini'    => $ini,
            'fim'    => $fim,
            'turmas' => $turmas,
            'dias'   => $dias,
            'intervalos' => $intervalos,
            'limbo'  => $limbo,
        ];
    }

    public static function montar(array $todosHorarios): array
    {
        $intervalos = self::intervalosPorCurso();

        // 1. Agrupar por turma (dia_semana = 0 → limbo: sem horário atribuído)
        $raw = [];
        foreach ($todosHorarios as $h) {
            $dia = (int)$h['dia_semana'];
            if ($dia > 5) continue;
            $tid = $h['turma_id'];
            if (!isset($raw[$tid])) {
                $raw[$tid] = [
                    'curso_id'   => (int)$h['curso_id'],
                    'curso_nome' => $h['curso_nome'],
                    'turma_nome' => $h['serie_periodo'],
                    'duracao'    => max(1, (int)$h['duracao_aula_minutos']),
                    'turno_ini'  => TimeHelper::toMinutes($h['turno_inicio']),
                    'turno_fim'  => TimeHelper::toMinutes($h['turno_fim']),
                    'por_dia'    => [1=>[], 2=>[], 3=>[], 4=>[], 5=>[]],
                    'limbo'      => [],
                ];
            }
            if ($dia < 1) {
                $raw[$tid]['limbo'][] = $h;
                continue;
            }
            $raw[$tid]['por_dia'][$dia][] = $h;
        }

        // 2. Montar grade com slots do turno completo (incluindo linhas de intervalo)
        $grade = [];
        foreach ($raw as $tid => $tData) {
            $dur      = $tData['duracao'];
            $turnoIni = $tData['turno_ini'];
            $turnoFim = $tData['turno_fim'];
            $cursoId  = $tData['curso_id'];
            $ivList   = array_values($intervalos[$cursoId] ?? []);

            // Cada slot: ['min'=>int, 'fim'=>int, 'type'=>'aula'|'intervalo']
            $slots = [];
            $t = $turnoIni;
            while ($t < $turnoFim) {
                $inIv = null;
                foreach ($ivList as $iv) {
                    if ($t >= $iv['inicio'] && $t < $iv['fim']) { $inIv = $iv; break; }
                }
                if ($inIv) {
                    $slots[] = ['min' => $t, 'fim' => $inIv['fim'], 'type' => 'intervalo'];
                    $t = $inIv['fim'];
                } else {
                    if ($t + $dur > $turnoFim) break;
                    $slots[] = ['min' => $t, 'fim' => $t + $dur, 'type' => 'aula'];
                    $t += $dur;
                }
            }

            $numSlots = count($slots);
            if ($numSlots === 0) continue;

            // slotMap: hora_inicio (minutos) → índice (apenas slots de aula)
            $slotMap = [];
            foreach ($slots as $idx => $slot) {
                if ($slot['type'] === 'aula') $slotMap[$slot['min']] = $idx;
            }

            $grid = $skip = [];
            for ($dia = 1; $dia <= 5; $dia++) {
                $grid[$dia] = array_fill(0, $numSlots, null);
                $skip[$dia] = array_fill(0, $numSlots, false);
            }

            // Um bloco POR LINHA de horário: cada slot ocupado repete disciplina,
            // o horário daquela linha e o professor. Assim nenhum bloco fica alto
            // com um vazio entre o nome e a faixa do professor — e o comportamento
            // fica igual ao de quem já era partido por intervalo.
            // Usa qtd_aulas para contar slots — hora_fim no BD pode ignorar intervalo.
            foreach ($tData['por_dia'] as $dia => $diaList) {
                foreach ($diaList as $h) {
                    $hIni     = TimeHelper::toMinutes($h['hora_inicio']);
                    $qtdAulas = max(1, (int)$h['qtd_aulas']);
                    $firstIdx = $slotMap[$hIni] ?? null;
                    if ($firstIdx === null) continue;

                    $consumed = 0;
                    for ($i = $firstIdx; $i < $numSlots && $consumed < $qtdAulas; $i++) {
                        if ($slots[$i]['type'] === 'intervalo') continue;
                        $grid[$dia][$i] = array_merge($h, [
                            'rowspan'  => 1,
                            'slot_ini' => $slots[$i]['min'],
                            'slot_fim' => $slots[$i]['fim'],
                        ]);
                        $consumed++;
                    }
                }
            }

            $grade[$tid] = [
                'curso_nome' => $tData['curso_nome'],
                'turma_nome' => $tData['turma_nome'],
                'duracao'    => $dur,
                'slots'      => $slots,
                'num_slots'  => $numSlots,
                'grid'       => $grid,
                'skip'       => $skip,
                'limbo'      => $tData['limbo'],
            ];
        }

        return $grade;
    }

    /** Intervalos deduplicados por curso_id (flat, sem duplicar por dia) */
    private static function intervalosPorCurso(): array
    {
        $intervalos = [];
        foreach (Database::fetchAll("SELECT * FROM intervalos_curso ORDER BY hora_inicio") as $iv) {
            $inicio = TimeHelper::toMinutes($iv['hora_inicio']);
            $fim    = TimeHelper::toMinutes($iv['hora_fim']);
            $key    = $iv['curso_id'] . '-' . $inicio . '-' . $fim;
            $intervalos[$iv['curso_id']][$key] = ['inicio' => $inicio, 'fim' => $fim];
        }
        return $intervalos;
    }
}
