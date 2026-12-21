<?php

namespace App\Controllers;

use App\Models\{Horario, Turma, Professor, Sala, Semestre, Curso};
use App\Core\Database;
use App\Services\{ScheduleGenerator, Exporter, FeasibilityChecker, MoodleExporter, TimeHelper, GradeLayout, PdfExporter};

class HorariosController extends BaseController
{
    // ── Semestres ─────────────────────────────────────────────────
    public function index(): void
    {
        $semestres = Database::fetchAll("SELECT * FROM semestres ORDER BY created_at DESC");
        foreach ($semestres as &$s) {
            $s['qtd_atribuicoes'] = Semestre::countAtribuicoes($s['id']);
            $s['ultima_geracao']  = Database::fetchOne(
                "SELECT id, status, created_at FROM geracoes WHERE semestre_id = ? ORDER BY created_at DESC LIMIT 1",
                [$s['id']]
            );
            // O status gravado é do momento da geração; ajustes manuais na grade
            // (tirar algo do limbo, por exemplo) não o atualizam. Recalcula.
            if ($s['ultima_geracao']) {
                $situacao = Horario::situacao((int)$s['ultima_geracao']['id']);
                if ($situacao) $s['ultima_geracao']['status'] = $situacao['status'];
            }
            $s['avisos_viabilidade'] = FeasibilityChecker::verificar((int)$s['id']);
        }
        unset($s);
        $flash = $this->getFlash();
        $this->render('horarios/index', compact('semestres', 'flash'));
    }

    public function novo(): void
    {
        $this->render('horarios/form', ['semestre' => null, 'flash' => null]);
    }

    public function salvar(): void
    {
        $id       = $this->post('id');
        $semestre = (int)$this->post('semestre', 1);
        $ano      = (int)$this->post('ano', (int)date('Y'));
        if ($id) {
            Database::query(
                "UPDATE semestres SET semestre = ?, ano = ? WHERE id = ?",
                [$semestre, $ano, (int)$id]
            );
            $this->flash('success', 'Semestre atualizado.');
            $this->redirect('/horarios');
        } else {
            Database::query(
                "INSERT INTO semestres (semestre, ano) VALUES (?, ?)",
                [$semestre, $ano]
            );
            $semestreId = (int)Database::lastInsertId();
            $this->flash('success', 'Semestre criado. Agora atribua os professores.');
            $this->redirect('/horarios');
        }
    }

    public function editar(string $id): void
    {
        $semestre = Database::fetchOne("SELECT * FROM semestres WHERE id = ?", [(int)$id]);
        if (!$semestre) $this->redirect('/horarios');
        $this->render('horarios/form', compact('semestre') + ['flash' => null]);
    }

    public function deletar(): void
    {
        $id = (int)$this->post('id');
        if ($id) {
            Database::query("DELETE FROM semestres WHERE id = ?", [$id]);
            $this->flash('success', 'Semestre removido.');
        }
        $this->redirect('/horarios');
    }

    // ── Detalhe (obsoleto — redireciona para índice) ──────────────
    public function detalhe(string $id): void
    {
        $this->redirect('/horarios');
    }

    // ── Atribuição em massa: tela ─────────────────────────────────
    public function verImportarAtribuicao(string $id): void
    {
        $semestreId = (int)$id;
        $semestre   = Database::fetchOne("SELECT * FROM semestres WHERE id = ?", [$semestreId]);
        if (!$semestre) $this->redirect('/horarios');
        $flash = $this->getFlash();
        $this->render('horarios/atribuir_importar', compact('semestre', 'semestreId', 'flash'));
    }

    // ── Atribuição em massa: processar ────────────────────────────
    public function importarAtribuicao(string $id): void
    {
        $semestreId = (int)$id;
        $semestre   = Database::fetchOne("SELECT * FROM semestres WHERE id = ?", [$semestreId]);
        if (!$semestre) $this->redirect('/horarios');

        $texto  = $this->post('linhas', '');
        $linhas = array_filter(array_map('trim', explode("\n", $texto)));

        // Cache de professores que lecionam no semestre: nome minúsculo → id
        $profMap = [];
        foreach (Database::fetchAll(
            "SELECT p.id, p.nome FROM professores p JOIN semestres sem ON sem.id = ?
             WHERE " . Professor::condNoSemestre('p', 'sem'),
            [$semestreId]
        ) as $p) {
            $profMap[strtolower(trim($p['nome']))] = (int)$p['id'];
        }

        // Cache de disciplinas do semestre: nome minúsculo → [ids]
        $discMap = [];
        foreach (Database::fetchAll(
            "SELECT d.id, d.nome FROM disciplinas d
             JOIN semestres sem ON sem.id = ?
             WHERE d.ativo = 1 AND (d.semestre_oferta & sem.semestre) > 0",
            [$semestreId]
        ) as $d) {
            $discMap[strtolower(trim($d['nome']))][] = (int)$d['id'];
        }

        $atribuidas = 0;
        $puladas    = 0;
        $erros      = [];
        $slotCount  = []; // [disciplina_id] => próximo slot

        foreach ($linhas as $linha) {
            $linha = trim($linha, " \r\n");
            if ($linha === '') continue;

            // Separa no ÚLTIMO " - " para suportar hífens no nome da disciplina
            $pos = strrpos($linha, ' - ');
            if ($pos === false) {
                $puladas++;
                $erros[] = 'Formato inválido: "' . $linha . '"';
                continue;
            }

            $discNome = trim(substr($linha, 0, $pos));
            $profNome = trim(substr($linha, $pos + 3));

            $profId = $profMap[strtolower($profNome)] ?? null;
            if (!$profId) {
                $puladas++;
                $erros[] = 'Professor não encontrado: "' . $profNome . '"';
                continue;
            }

            $discIds = $discMap[strtolower($discNome)] ?? [];
            if (empty($discIds)) {
                $puladas++;
                $erros[] = 'Disciplina não encontrada: "' . $discNome . '"';
                continue;
            }

            foreach ($discIds as $discId) {
                $slot = ($slotCount[$discId] ?? 0) + 1;
                $slotCount[$discId] = $slot;
                Database::query(
                    "INSERT INTO semestre_atribuicoes (semestre_id, disciplina_id, professor_id, slot)
                     VALUES (?, ?, ?, ?)
                     ON CONFLICT(semestre_id, disciplina_id, slot)
                     DO UPDATE SET professor_id = excluded.professor_id",
                    [$semestreId, $discId, $profId, $slot]
                );
                $atribuidas++;
            }
        }

        $msg = "{$atribuidas} atribuição(ões) salva(s).";
        if ($puladas) $msg .= " {$puladas} linha(s) com problema.";
        if (!empty($erros)) {
            $this->flash('warning', $msg . ' Erros: ' . implode('; ', array_slice($erros, 0, 5)));
        } else {
            $this->flash('success', $msg);
        }
        $this->redirect('/horarios/' . $semestreId . '/atribuir');
    }

    // ── Atribuição: tela ──────────────────────────────────────────
    public function verAtribuir(string $id): void
    {
        $semestreId  = (int)$id;
        $semestre    = Database::fetchOne("SELECT * FROM semestres WHERE id = ?", [$semestreId]);
        if (!$semestre) $this->redirect('/horarios');

        $disciplinas = Semestre::disciplinasComAtribuicao($semestreId);
        $professores = Professor::doSemestre($semestreId);
        $salas       = Sala::allAtivas();
        $semAtribuir = 0;
        $semSala     = 0;
        foreach ($disciplinas as $d) {
            $atribuidos  = count($d['professores_atribuidos'] ?? []);
            $necessarios = max(1, (int)($d['qtd_professores'] ?? 1));
            $semAtribuir += max(0, $necessarios - $atribuidos);
            if (empty($d['sala_atribuida'])) $semSala++;
        }
        // Agrupa por NDA. Disciplinas sem vínculo caem em "Qualquer NDA", que vai
        // por último: os núcleos nomeados é que orientam a distribuição.
        $grupos = [];
        foreach ($disciplinas as $d) {
            $chave = $d['nda_id'] !== null ? (int)$d['nda_id'] : 0;
            if (!isset($grupos[$chave])) {
                $grupos[$chave] = [
                    'nome'        => $d['nda_nome'] ?? 'Qualquer NDA',
                    'disciplinas' => [],
                ];
            }
            $grupos[$chave]['disciplinas'][] = $d;
        }
        uksort($grupos, function ($a, $b) use ($grupos) {
            if ($a === 0) return 1;      // "Qualquer NDA" sempre no fim
            if ($b === 0) return -1;
            return strcasecmp($grupos[$a]['nome'], $grupos[$b]['nome']);
        });

        $flash  = $this->getFlash();
        $avisos = FeasibilityChecker::verificar($semestreId);

        // Relatório de carga: agrupado pelo NDA do PROFESSOR (não da disciplina)
        $cargaPorNda = Semestre::cargaPorProfessor($semestreId);
        $ocupacaoSalas = Semestre::ocupacaoPorSala($semestreId);

        $this->render('horarios/atribuir', compact(
            'semestre', 'semestreId', 'disciplinas', 'grupos', 'professores', 'salas',
            'semAtribuir', 'semSala', 'flash', 'avisos', 'cargaPorNda', 'ocupacaoSalas'
        ));
    }

    // ── Atribuição: salvar ────────────────────────────────────────
    public function atribuir(string $id): void
    {
        $semestreId = (int)$id;
        $aoLimbo = Semestre::salvarAtribuicoes(
            $semestreId,
            $this->post('atribuicao', []),
            $this->post('sala', [])
        );
        if ($aoLimbo) {
            $this->flash(
                'warning',
                'Atribuições salvas. Por conflito de horário do professor, foram enviadas ao limbo: '
                . implode(', ', $aoLimbo) . '. Reposicione na grade ou regere o horário.'
            );
            $this->redirect('/horarios/' . $semestreId . '/atribuir');
            return;
        }

        // Se ainda restam disciplinas sem professor ou sem sala, permanece na
        // tela de atribuição em vez de voltar para a listagem.
        $semAtribuir = 0;
        $semSala     = 0;
        foreach (Semestre::disciplinasComAtribuicao($semestreId) as $d) {
            $atribuidos  = count($d['professores_atribuidos'] ?? []);
            $necessarios = max(1, (int)($d['qtd_professores'] ?? 1));
            $semAtribuir += max(0, $necessarios - $atribuidos);
            if (empty($d['sala_atribuida'])) $semSala++;
        }

        if ($semAtribuir > 0 || $semSala > 0) {
            $this->flash('warning', 'Atribuições salvas. Ainda há disciplinas sem professor ou sem sala.');
            $this->redirect('/horarios/' . $semestreId . '/atribuir');
            return;
        }

        $this->flash('success', 'Atribuições salvas.');
        $this->redirect('/horarios');
    }

    // ── Atribuição: quadro drag & drop (só professores) ───────────
    // Tela alternativa à dos dropdowns: blocos de disciplina arrastados para
    // áreas de professor. Não mexe em salas — o form reenvia as atuais em
    // campos ocultos, porque salvarAtribuicoes() regrava a tabela inteira.
    public function verQuadroAtribuicao(string $id): void
    {
        $semestreId = (int)$id;
        $semestre   = Database::fetchOne("SELECT * FROM semestres WHERE id = ?", [$semestreId]);
        if (!$semestre) $this->redirect('/horarios');

        $disciplinas = Semestre::disciplinasComAtribuicao($semestreId);
        $professores = Professor::doSemestre($semestreId);
        $flash       = $this->getFlash();
        $avisos      = FeasibilityChecker::verificar($semestreId);

        $this->render('horarios/atribuir_quadro', compact(
            'semestre', 'semestreId', 'disciplinas', 'professores', 'flash', 'avisos'
        ));
    }

    // Salvar do quadro: mesma gravação da tela clássica, mas sempre volta ao
    // quadro — é uma bancada de trabalho, não um passo de um assistente.
    public function atribuirQuadro(string $id): void
    {
        $semestreId = (int)$id;
        $aoLimbo = Semestre::salvarAtribuicoes(
            $semestreId,
            $this->post('atribuicao', []),
            $this->post('sala', [])
        );
        if ($aoLimbo) {
            $this->flash(
                'warning',
                'Atribuições salvas. Por conflito de horário do professor, foram enviadas ao limbo: '
                . implode(', ', $aoLimbo) . '. Reposicione na grade ou regere o horário.'
            );
        } else {
            $this->flash('success', 'Atribuições salvas.');
        }
        $this->redirect('/horarios/' . $semestreId . '/atribuir/quadro');
    }

    // ── Ensalamento: tela ─────────────────────────────────────────
    public function verEnsalamento(string $id): void
    {
        $semestreId = (int)$id;
        $semestre   = Database::fetchOne("SELECT * FROM semestres WHERE id = ?", [$semestreId]);
        if (!$semestre) $this->redirect('/horarios');

        $turmas = Semestre::turmasComSala($semestreId);
        $salas  = Sala::allAtivas();
        $flash  = $this->getFlash();

        $this->render('horarios/ensalamento', compact(
            'semestre', 'semestreId', 'turmas', 'salas', 'flash'
        ));
    }

    // ── Ensalamento: salvar ───────────────────────────────────────
    public function ensalar(string $id): void
    {
        $semestreId = (int)$id;
        Semestre::salvarSalas($semestreId, $this->post('ensalamento', []));
        $this->flash('success', 'Salas atribuídas.');
        $this->redirect('/horarios');
    }

    // ── Geração: tela (obsoleta) ──────────────────────────────────
    public function verGerar(string $id): void
    {
        $this->redirect('/horarios');
    }

    /** Frase que precisa ser digitada para substituir uma grade já gerada. */
    public const FRASE_REGERAR = 'REGERAR';

    // ── Geração ───────────────────────────────────────────────────
    public function gerar(string $id): void
    {
        $semestreId = (int)$id;
        $semestre   = Database::fetchOne("SELECT * FROM semestres WHERE id = ?", [$semestreId]);
        if (!$semestre) $this->redirect('/horarios');

        // Regerar apaga a grade atual, com os ajustes manuais: exige a frase
        // digitada (janela do app.js). Conferido aqui também, para um POST sem
        // a janela (JS desligado, outra aba antiga) não passar direto.
        $temGrade = (bool) Database::fetchValue(
            "SELECT 1 FROM horarios h JOIN geracoes g ON g.id = h.geracao_id
             WHERE g.semestre_id = ? LIMIT 1",
            [$semestreId]
        );
        $digitada = strtoupper(trim((string)$this->post('confirmacao', '')));
        if ($temGrade && $digitada !== self::FRASE_REGERAR) {
            $this->flash('danger', 'Nada foi alterado: para regerar, digite ' . self::FRASE_REGERAR . ' na confirmação.');
            $ref  = $_SERVER['HTTP_REFERER'] ?? '';
            $path = (string) parse_url($ref, PHP_URL_PATH);
            $this->redirect(str_starts_with($path, BASE_PATH . '/') ? substr($path, strlen(BASE_PATH)) : '/horarios');
        }

        $pesosPost = $this->post('pesos', []);
        $pesos = [];
        foreach ($pesosPost as $chave => $valor) {
            $pesos[$chave] = (float)$valor;
            Database::query("UPDATE configuracoes_soft SET valor = ? WHERE chave = ?", [(float)$valor, $chave]);
        }

        // Remove geração anterior do semestre (cascade apaga os horários)
        Database::query("DELETE FROM geracoes WHERE semestre_id = ?", [$semestreId]);

        $descricao = $semestre['semestre'] . 'º Semestre / ' . $semestre['ano'];
        Database::query(
            "INSERT INTO geracoes (semestre_id, descricao, status, configuracao, created_at)
             VALUES (?, ?, 'processando', ?, ?)",
            [$semestreId, $descricao, json_encode($pesos), date('Y-m-d H:i:s')]
        );
        $geracaoId = (int)Database::lastInsertId();

        try {
            // Os movimentos compostos do gerador levam segundos com os dados
            // reais; o padrão de 30s do PHP não pode cortar a geração no meio.
            @set_time_limit(300);
            $gerador   = new ScheduleGenerator($geracaoId, $semestreId, $pesos);
            $resultado = $gerador->gerar();
            $this->flash(
                $resultado['status'] === 'concluido' ? 'success' : 'warning',
                "Geração concluída: {$resultado['atividades_agendadas']} agendadas, {$resultado['atividades_falhas']} falhas."
            );
        } catch (\Throwable $e) {
            Database::query(
                "UPDATE geracoes SET status='erro', log=?, finished_at=? WHERE id=?",
                [$e->getMessage(), date('Y-m-d H:i:s'), $geracaoId]
            );
            $this->flash('danger', 'Erro na geração: ' . $e->getMessage());
            $this->redirect('/horarios');
            return;
        }

        $this->redirect('/horarios/geracao/' . $geracaoId . '/grade');
    }

    // ── Grade completa (todas as turmas × dias × slots) ──────────
    public function verGrade(string $geracaoId): void
    {
        $geracaoId     = (int)$geracaoId;
        $geracao       = Database::fetchOne("SELECT * FROM geracoes WHERE id=?", [$geracaoId]);
        if (!$geracao) $this->redirect('/horarios');

        $semestreId    = $geracao['semestre_id'] ?? null;
        $todosHorarios = Horario::porGeracao($geracaoId);

        // Métricas de qualidade (sempre sobre o conjunto completo, sem filtro)
        $qualidade = $this->metricasQualidade($todosHorarios);

        // Filtros de visualização (grade fica somente leitura quando ativos)
        $cursoFiltro = (int)$this->get('curso_id', 0);
        $turmaFiltro = (int)$this->get('turma_id', 0);
        $profFiltro  = (int)$this->get('professor_id', 0);
        $salaFiltro  = (int)$this->get('sala_id', 0);
        $filtroAtivo = $cursoFiltro || $turmaFiltro || $profFiltro || $salaFiltro;

        if ($filtroAtivo) {
            $todosHorarios = array_values(array_filter(
                $todosHorarios,
                function ($h) use ($cursoFiltro, $turmaFiltro, $profFiltro, $salaFiltro) {
                    if ($cursoFiltro && (int)$h['curso_id'] !== $cursoFiltro) return false;
                    if ($turmaFiltro && (int)$h['turma_id'] !== $turmaFiltro) return false;
                    if ($profFiltro && (int)$h['professor_id'] !== $profFiltro) return false;
                    if ($salaFiltro && (int)($h['sala_id'] ?? 0) !== $salaFiltro) return false;
                    return true;
                }
            ));
        }

        // Listas para os selects de filtro
        $cursosFiltro      = Curso::allAtivos();
        $turmasFiltro      = Turma::allComCurso();
        $professoresFiltro = Professor::doSemestre((int)$geracao['semestre_id'], $geracaoId);
        $salasFiltro       = Sala::allAtivas();

        // Malha visual da grade (mesma estrutura usada pela exportação em PDF)
        $grade = \App\Services\GradeLayout::montar($todosHorarios);

        // Com professor filtrado, a semana dele sai numa tabela só, sem separar
        // por curso/turma.
        $agendaProf = $profFiltro
            ? \App\Services\GradeLayout::montarPorProfessor($todosHorarios, $grade)
            : null;

        // Disciplinas que mudaram de turma DEPOIS desta geração: a grade abaixo
        // está desatualizada. Só avisamos — regerar é ação explícita do usuário.
        $desatualizadas = FeasibilityChecker::gradesDesatualizadas($geracaoId);

        // Lacunas das turmas: turnos SEM aula, para sombrear as células na grade.
        // É só exibição — o gerador já trata isso como restrição dura.
        $turnosMin = [];
        foreach (\App\Models\Turno::todos() as $chave => $t) {
            $turnosMin[$chave] = [
                'inicio' => TimeHelper::toMinutes($t['inicio']),
                'fim'    => TimeHelper::toMinutes($t['fim']),
            ];
        }
        $turmaLiberado = [];
        foreach (Database::fetchAll("SELECT turma_id, dia_semana, turno FROM disponibilidade_turma") as $l) {
            $turmaLiberado[(int)$l['turma_id']][(int)$l['dia_semana']][$l['turno']] = true;
        }

        // Anotações de turma desta geração (as de bloco vêm em horarios.observacao)
        $anotacoesTurma = [];
        foreach (Database::fetchAll(
            "SELECT turma_id, texto FROM anotacoes_turma WHERE geracao_id = ?", [$geracaoId]
        ) as $a) {
            $anotacoesTurma[(int)$a['turma_id']] = $a['texto'];
        }

        // Disponibilidade por turno de cada professor, para o arraste pintar
        // verde (preferido) e amarelo (só se precisar).
        $dispProfessor = [];
        foreach (Database::fetchAll("SELECT professor_id, dia_semana, turno, estado FROM disponibilidade_professor") as $l) {
            $dispProfessor[(int)$l['professor_id']][(int)$l['dia_semana']][$l['turno']] =
                (int)$l['estado'] === 2 ? 2 : 1;
        }

        // Ocupação de cada professor, em minutos, para o destaque durante o
        // arraste. Vai pronta do servidor porque aqui os horários são exatos —
        // reconstruir isso no JS a partir do DOM seria frágil.
        $ocupacaoProf = [];
        foreach ($todosHorarios as $h) {
            if ((int)$h['dia_semana'] === 0) continue;   // limbo não ocupa horário
            $ocupacaoProf[] = [
                'prof'  => (int)$h['professor_id'],
                'turma' => (int)$h['turma_id'],
                'dia'   => (int)$h['dia_semana'],
                'ini'   => TimeHelper::toMinutes($h['hora_inicio']),
                'fim'   => TimeHelper::toMinutes($h['hora_fim']),
            ];
        }

        $this->render('horarios/grade', compact(
            'grade', 'agendaProf', 'geracao', 'geracaoId', 'semestreId',
            'cursoFiltro', 'turmaFiltro', 'profFiltro', 'salaFiltro', 'filtroAtivo',
            'cursosFiltro', 'turmasFiltro', 'professoresFiltro', 'salasFiltro',
            'qualidade', 'desatualizadas', 'ocupacaoProf', 'turnosMin', 'turmaLiberado', 'dispProfessor', 'anotacoesTurma'
        ));
    }

    /**
     * API: libera (ou retira) esta geração da consulta pública.
     *
     * Enquanto o horário está sendo elaborado ele não deve aparecer em
     * /publico; a liberação é sempre um ato explícito.
     */
    public function publicar(): void
    {
        header('Content-Type: application/json');
        $raw       = json_decode(file_get_contents('php://input'), true) ?? [];
        $geracaoId = (int)($raw['geracao_id'] ?? 0);
        $publico   = !empty($raw['publico']) ? 1 : 0;

        if (!$geracaoId) {
            echo json_encode(['ok' => false, 'erro' => 'Geração inválida']);
            return;
        }

        Database::query("UPDATE geracoes SET publico = ? WHERE id = ?", [$publico, $geracaoId]);
        echo json_encode(['ok' => true, 'publico' => $publico]);
    }

    /**
     * API: grava ou remove uma anotação da grade.
     *
     * tipo=bloco → coluna `observacao` do horário (acompanha o bloco se ele for
     * arrastado). tipo=turma → tabela `anotacoes_turma`, presa à geração.
     * Texto vazio REMOVE a anotação — é assim que o usuário apaga.
     */
    public function anotar(): void
    {
        header('Content-Type: application/json');
        $raw   = json_decode(file_get_contents('php://input'), true) ?? [];
        $tipo  = $raw['tipo'] ?? '';
        $id    = (int)($raw['id'] ?? 0);
        $texto = trim((string)($raw['texto'] ?? ''));

        // Corta sem quebrar acento: mbstring é proibido no projeto.
        if (preg_match('/^.{0,200}/us', $texto, $m)) $texto = $m[0];

        if (!$id) {
            echo json_encode(['ok' => false, 'erro' => 'Alvo inválido']);
            return;
        }

        if ($tipo === 'bloco') {
            Database::query(
                "UPDATE horarios SET observacao = ? WHERE id = ?",
                [$texto !== '' ? $texto : null, $id]
            );
            echo json_encode(['ok' => true, 'texto' => $texto]);
            return;
        }

        if ($tipo === 'turma') {
            $geracaoId = (int)($raw['geracao_id'] ?? 0);
            if (!$geracaoId) {
                echo json_encode(['ok' => false, 'erro' => 'Geração não informada']);
                return;
            }
            if ($texto === '') {
                Database::query(
                    "DELETE FROM anotacoes_turma WHERE geracao_id = ? AND turma_id = ?",
                    [$geracaoId, $id]
                );
            } else {
                Database::query(
                    "INSERT INTO anotacoes_turma (geracao_id, turma_id, texto) VALUES (?, ?, ?)
                     ON CONFLICT(geracao_id, turma_id) DO UPDATE SET texto = excluded.texto",
                    [$geracaoId, $id, $texto]
                );
            }
            echo json_encode(['ok' => true, 'texto' => $texto]);
            return;
        }

        echo json_encode(['ok' => false, 'erro' => 'Tipo desconhecido']);
    }

    /**
     * Visualização da grade POR SALA — para conferir o ensalamento.
     *
     * Página à parte da grade por turma: aqui é só leitura, sem arrastar,
     * anotar ou exportar. O eixo de tempo é comum a todas as salas
     * (GradeLayout::montarPorSala), para dar para comparar lado a lado.
     */
    public function verGradeSalas(string $geracaoId): void
    {
        $geracaoId = (int)$geracaoId;
        $geracao   = Database::fetchOne("SELECT * FROM geracoes WHERE id = ?", [$geracaoId]);
        if (!$geracao) $this->redirect('/horarios');

        $horarios = Horario::porGeracao($geracaoId);

        // Mesmos filtros da grade por turma
        $cursoFiltro = (int)$this->get('curso_id', 0);
        $turmaFiltro = (int)$this->get('turma_id', 0);
        $profFiltro  = (int)$this->get('professor_id', 0);
        $salaFiltro  = (int)$this->get('sala_id', 0);
        $filtroAtivo = $cursoFiltro || $turmaFiltro || $profFiltro || $salaFiltro;

        if ($filtroAtivo) {
            $horarios = array_values(array_filter(
                $horarios,
                function ($h) use ($cursoFiltro, $turmaFiltro, $profFiltro, $salaFiltro) {
                    if ($cursoFiltro && (int)$h['curso_id'] !== $cursoFiltro) return false;
                    if ($turmaFiltro && (int)$h['turma_id'] !== $turmaFiltro) return false;
                    if ($profFiltro && (int)$h['professor_id'] !== $profFiltro) return false;
                    if ($salaFiltro && (int)($h['sala_id'] ?? 0) !== $salaFiltro) return false;
                    return true;
                }
            ));
        }

        $salas = GradeLayout::montarPorSala($horarios);

        // Listas dos selects (sempre completas, mesmo com filtro aplicado)
        $cursosFiltro      = Curso::allAtivos();
        $turmasFiltro      = Turma::allComCurso();
        $professoresFiltro = Professor::doSemestre((int)$geracao['semestre_id'], $geracaoId);
        $salasFiltro       = Sala::allAtivas();

        $config = require ROOT_PATH . '/config/app.php';
        $dias   = $config['dias_semana'] ?? [1=>'Segunda',2=>'Terça',3=>'Quarta',4=>'Quinta',5=>'Sexta'];

        $this->render('horarios/grade_salas', compact(
            'geracao', 'geracaoId', 'salas', 'dias',
            'cursoFiltro', 'turmaFiltro', 'profFiltro', 'salaFiltro', 'filtroAtivo',
            'cursosFiltro', 'turmasFiltro', 'professoresFiltro', 'salasFiltro'
        ));
    }

    // ── API: mover horário (drag & drop) ─────────────────────────
    public function moverHorario(): void
    {
        header('Content-Type: application/json');
        $raw            = json_decode(file_get_contents('php://input'), true) ?? [];
        $horarioId      = (int)($raw['horario_id'] ?? 0);
        $novoDia        = (int)($raw['novo_dia'] ?? 0);
        $novaHoraInicio = trim($raw['nova_hora_inicio'] ?? '');

        if (!$horarioId || $novoDia < 0 || $novoDia > 5) {
            echo json_encode(['ok' => false, 'erro' => 'Dados inválidos']);
            return;
        }

        $h = Database::fetchOne("SELECT * FROM horarios WHERE id=?", [$horarioId]);
        if (!$h) {
            echo json_encode(['ok' => false, 'erro' => 'Horário não encontrado']);
            return;
        }

        // Estado anterior (para o "Desfazer" no front)
        $anterior = ['dia' => (int)$h['dia_semana'], 'hora_inicio' => substr($h['hora_inicio'], 0, 5)];

        // Mover para o limbo (dia_semana = 0: sem horário atribuído)
        if ($novoDia === 0) {
            Database::query("UPDATE horarios SET dia_semana=0 WHERE id=?", [$horarioId]);
            echo json_encode(['ok' => true, 'anterior' => $anterior]);
            return;
        }

        if ($novaHoraInicio !== '') {
            $novaHoraInicio = TimeHelper::toHms($novaHoraInicio);
            $janela = $this->calcularJanelaAula($horarioId, $novaHoraInicio);
            if ($janela === null) {
                echo json_encode(['ok' => false, 'erro' => 'A disciplina não cabe neste horário: ultrapassaria o fim do turno.']);
                return;
            }
            $novaHoraFim = $janela['fim'];
        } else {
            $novaHoraInicio = TimeHelper::toHms($h['hora_inicio']);
            $novaHoraFim    = TimeHelper::toHms($h['hora_fim']);
        }

        // Sem mudança
        if ((int)$h['dia_semana'] === $novoDia
            && TimeHelper::toHms($h['hora_inicio']) === $novaHoraInicio
        ) {
            echo json_encode(['ok' => true, 'anterior' => $anterior]);
            return;
        }

        $erro = $this->conflitosNaPosicao($h, $novoDia, $novaHoraInicio, $novaHoraFim, [$horarioId])
             ?? $this->progressaoPiora((int)$h['geracao_id'], [$horarioId => [$novoDia, $novaHoraInicio, $novaHoraFim]]);
        if ($erro !== null) {
            echo json_encode(['ok' => false, 'erro' => $erro]);
            return;
        }

        Database::query(
            "UPDATE horarios SET dia_semana=?, hora_inicio=?, hora_fim=? WHERE id=?",
            [$novoDia, $novaHoraInicio, $novaHoraFim, $horarioId]
        );
        echo json_encode(['ok' => true, 'anterior' => $anterior]);
    }

    // ── API: trocar dois horários de lugar (swap) ─────────────────
    public function trocarHorarios(): void
    {
        header('Content-Type: application/json');
        $raw = json_decode(file_get_contents('php://input'), true) ?? [];
        $idA = (int)($raw['horario_a'] ?? 0);
        $idB = (int)($raw['horario_b'] ?? 0);

        if (!$idA || !$idB || $idA === $idB) {
            echo json_encode(['ok' => false, 'erro' => 'Dados inválidos']);
            return;
        }

        $a = Database::fetchOne("SELECT * FROM horarios WHERE id=?", [$idA]);
        $b = Database::fetchOne("SELECT * FROM horarios WHERE id=?", [$idB]);
        if (!$a || !$b) {
            echo json_encode(['ok' => false, 'erro' => 'Horário não encontrado']);
            return;
        }
        if ($a['geracao_id'] !== $b['geracao_id'] || $a['turma_id'] !== $b['turma_id']) {
            echo json_encode(['ok' => false, 'erro' => 'Só é possível trocar disciplinas da mesma turma.']);
            return;
        }
        if ((int)$a['dia_semana'] < 1 || (int)$b['dia_semana'] < 1) {
            echo json_encode(['ok' => false, 'erro' => 'Não é possível trocar com item do limbo.']);
            return;
        }

        // Cada um assume a posição do outro (durações podem diferir)
        $janelaA = $this->calcularJanelaAula($idA, substr($b['hora_inicio'], 0, 5));
        $janelaB = $this->calcularJanelaAula($idB, substr($a['hora_inicio'], 0, 5));
        if ($janelaA === null || $janelaB === null) {
            echo json_encode(['ok' => false, 'erro' => 'A troca não cabe: uma das disciplinas ultrapassaria o fim do turno.']);
            return;
        }
        $diaA = (int)$b['dia_semana'];
        $diaB = (int)$a['dia_semana'];

        // Se caírem no mesmo dia com durações diferentes, não podem se sobrepor
        if ($diaA === $diaB
            && $janelaA['inicio'] < $janelaB['fim'] && $janelaB['inicio'] < $janelaA['fim']
        ) {
            echo json_encode(['ok' => false, 'erro' => 'A troca não cabe: as disciplinas se sobreporiam (durações diferentes).']);
            return;
        }

        $excluir = [$idA, $idB];
        $erro = $this->conflitosNaPosicao($a, $diaA, $janelaA['inicio'], $janelaA['fim'], $excluir)
             ?? $this->conflitosNaPosicao($b, $diaB, $janelaB['inicio'], $janelaB['fim'], $excluir)
             ?? $this->progressaoPiora((int)$a['geracao_id'], [
                    $idA => [$diaA, $janelaA['inicio'], $janelaA['fim']],
                    $idB => [$diaB, $janelaB['inicio'], $janelaB['fim']],
                ]);
        if ($erro !== null) {
            echo json_encode(['ok' => false, 'erro' => $erro]);
            return;
        }

        Database::beginTransaction();
        try {
            Database::query(
                "UPDATE horarios SET dia_semana=?, hora_inicio=?, hora_fim=? WHERE id=?",
                [$diaA, $janelaA['inicio'], $janelaA['fim'], $idA]
            );
            Database::query(
                "UPDATE horarios SET dia_semana=?, hora_inicio=?, hora_fim=? WHERE id=?",
                [$diaB, $janelaB['inicio'], $janelaB['fim'], $idB]
            );
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            echo json_encode(['ok' => false, 'erro' => 'Erro ao trocar: ' . $e->getMessage()]);
            return;
        }

        echo json_encode(['ok' => true]);
    }

    /**
     * Métricas de qualidade da geração por professor:
     * dias de aula, buracos de dias na semana, janelas (min) e carga (min).
     */
    private function metricasQualidade(array $horarios): array
    {
        $porProf    = [];
        $eadPorProf = []; // nome => [disciplina_id => qtd_aulas_ead] (contado uma vez por disciplina)
        $totalAulas = 0;
        $noLimbo    = 0;
        foreach ($horarios as $h) {
            if ((int)$h['dia_semana'] < 1) {
                $noLimbo++;
                continue;
            }
            $totalAulas++;
            $nome = $h['professor_nome'];
            $porProf[$nome][(int)$h['dia_semana']][] = [
                'inicio'   => \App\Services\TimeHelper::toMinutes($h['hora_inicio']),
                'fim'      => \App\Services\TimeHelper::toMinutes($h['hora_fim']),
                'periodos' => max(1, (int)($h['qtd_aulas'] ?? 1)),
            ];
            $ead = (int)($h['qtd_aulas_ead'] ?? 0);
            if ($ead > 0) {
                $eadPorProf[$nome][(int)$h['disciplina_id']] = $ead;
            }
        }
        ksort($porProf, SORT_NATURAL | SORT_FLAG_CASE);

        $profs     = [];
        $comBuraco = 0;
        $totDias   = 0;
        foreach ($porProf as $nome => $dias) {
            $ds = array_keys($dias);
            sort($ds);
            $minutos  = 0;
            $periodos = 0; // nº de aulas (períodos), independente da duração-relógio
            foreach ($dias as $ints) {
                $minutos  += \App\Services\TimeHelper::totalMinutosDia($ints);
                $periodos += array_sum(array_column($ints, 'periodos'));
            }
            $buracos = (max($ds) - min($ds) + 1) - count($ds); // dias vazios entre o 1º e o último
            if ($buracos > 0) $comBuraco++;
            $totDias += count($ds);
            $aulas = array_sum(array_map('count', $dias));

            $ead       = array_sum($eadPorProf[$nome] ?? []); // aulas EaD (uma vez por disciplina)
            $periodos += $ead;

            $profs[] = [
                'nome'     => $nome,
                'dias'     => $ds,
                'buracos'  => $buracos,
                'minutos'  => $minutos,
                'aulas'    => $aulas,
                'periodos' => $periodos,
                'ead'      => $ead,
            ];
        }

        return [
            'professores' => $profs,
            'com_buraco'  => $comBuraco,
            'max_dias'    => empty($profs) ? 0 : max(array_map(fn($p) => count($p['dias']), $profs)),
            'media_dias'  => empty($profs) ? 0 : round($totDias / count($profs), 1),
            'total_aulas' => $totalAulas,
            'no_limbo'    => $noLimbo,
        ];
    }

    /**
     * Calcula início/fim de um horário começando em $horaInicio (HH:MM),
     * consumindo qtd_aulas slots e pulando os intervalos do curso.
     * Retorna null se ultrapassar o fim do turno.
     */
    private function calcularJanelaAula(int $horarioId, string $horaInicio): ?array
    {
        $disc = Database::fetchOne(
            "SELECT d.qtd_aulas, c.duracao_aula_minutos, c.id AS curso_id, c.turno_fim
             FROM disciplinas d JOIN cursos c ON c.id = d.curso_id
             WHERE d.id = (SELECT disciplina_id FROM horarios WHERE id = ?)",
            [$horarioId]
        );
        if (!$disc) return null;

        $qtdAulas = max(1, (int)$disc['qtd_aulas']);
        $aulaMin  = max(1, (int)$disc['duracao_aula_minutos']);
        $ivList   = [];
        foreach (Database::fetchAll("SELECT hora_inicio, hora_fim FROM intervalos_curso WHERE curso_id = ?", [$disc['curso_id']]) as $iv) {
            $ivList[] = [
                'inicio' => \App\Services\TimeHelper::toMinutes($iv['hora_inicio']),
                'fim'    => \App\Services\TimeHelper::toMinutes($iv['hora_fim']),
            ];
        }

        $t        = \App\Services\TimeHelper::toMinutes($horaInicio);
        $consumed = 0;
        while ($consumed < $qtdAulas) {
            $inIv = null;
            foreach ($ivList as $iv) {
                if ($t >= $iv['inicio'] && $t < $iv['fim']) { $inIv = $iv; break; }
            }
            if ($inIv) { $t = $inIv['fim']; continue; }
            $t += $aulaMin;
            $consumed++;
        }

        if ($t > \App\Services\TimeHelper::toMinutes($disc['turno_fim'])) return null;

        return [
            'inicio' => TimeHelper::toHms($horaInicio),
            'fim'    => TimeHelper::toHms(TimeHelper::fromMinutes($t)),
        ];
    }

    /**
     * Verifica conflitos de turma/professor/sala para o horário $h na posição
     * indicada, ignorando os ids em $excluir. Retorna mensagem de erro ou null.
     */
    /**
     * Progressão parcial (disciplina_turmas_extra) após um movimento:
     * a turma vinculada precisa ficar livre em pelo menos N encontros da
     * disciplina (N = `encontros`, ou todos). $novos[id] = [dia, ini, fim]
     * são as posições depois do movimento. Só recusa se PIORAR algum vínculo
     * envolvido — grade gerada antes do vínculo não trava o arrastar.
     */
    private function progressaoPiora(int $geracaoId, array $novos): ?string
    {
        $vinculos = Database::fetchAll(
            "SELECT x.disciplina_id, x.turma_id, x.encontros, d.nome AS disc, t.serie_periodo AS turma
             FROM disciplina_turmas_extra x
             JOIN disciplinas d ON d.id = x.disciplina_id
             JOIN cursos c ON c.id = d.curso_id AND c.progressao_parcial = 1
             JOIN turmas t ON t.id = x.turma_id"
        );
        if (!$vinculos) return null;

        $hs = Database::fetchAll(
            "SELECT id, disciplina_id, turma_id, dia_semana, hora_inicio, hora_fim
             FROM horarios WHERE geracao_id = ? AND dia_semana > 0", [$geracaoId]
        );
        $depois = [];
        $movidos = ['disc' => [], 'turma' => []];
        foreach (Database::fetchAll(
            "SELECT id, disciplina_id, turma_id, dia_semana, hora_inicio, hora_fim FROM horarios WHERE geracao_id = ?",
            [$geracaoId]
        ) as $h) {
            if (isset($novos[(int)$h['id']])) {
                [$h['dia_semana'], $h['hora_inicio'], $h['hora_fim']] = $novos[(int)$h['id']];
                $movidos['disc'][(int)$h['disciplina_id']] = true;
                $movidos['turma'][(int)$h['turma_id']]     = true;
            }
            if ((int)$h['dia_semana'] > 0) $depois[] = $h;
        }

        // Encontros da disciplina em que a turma vinculada não tem aula própria
        $livres = function (array $lista, int $disc, int $turma): array {
            $n = 0; $total = 0;
            foreach ($lista as $e) {
                if ((int)$e['disciplina_id'] !== $disc) continue;
                $total++;
                $ini = TimeHelper::toHms($e['hora_inicio']); $fim = TimeHelper::toHms($e['hora_fim']);
                $bate = false;
                foreach ($lista as $o) {
                    if ((int)$o['turma_id'] === $turma && (int)$o['dia_semana'] === (int)$e['dia_semana']
                        && TimeHelper::toHms($o['hora_inicio']) < $fim && TimeHelper::toHms($o['hora_fim']) > $ini) {
                        $bate = true; break;
                    }
                }
                if (!$bate) $n++;
            }
            return [$n, $total];
        };

        foreach ($vinculos as $v) {
            $disc = (int)$v['disciplina_id']; $turma = (int)$v['turma_id'];
            if (empty($movidos['disc'][$disc]) && empty($movidos['turma'][$turma])) continue;
            [$antes]          = $livres($hs, $disc, $turma);
            [$agora, $total]  = $livres($depois, $disc, $turma);
            $precisa = $v['encontros'] === null ? $total : min((int)$v['encontros'], $total);
            if ($agora < $precisa && $agora < $antes) {
                return "Progressão: a {$v['turma']} também assiste a {$v['disc']} e precisa ficar livre em "
                     . ($v['encontros'] === null ? 'todos os encontros' : "{$precisa} encontro(s)")
                     . " dela — este movimento tira isso.";
            }
        }
        return null;
    }

    private function conflitosNaPosicao(array $h, int $dia, string $ini, string $fim, array $excluir): ?string
    {
        // Comparação lexicográfica exige formato uniforme HH:MM:SS dos dois lados
        $ini = TimeHelper::toHms($ini);
        $fim = TimeHelper::toHms($fim);
        $checks = [
            ['turma_id',     (int)$h['turma_id'],          'Conflito de turma neste horário.'],
            ['professor_id', (int)($h['professor_id'] ?? 0), 'Conflito de professor neste horário.'],
            ['sala_id',      (int)($h['sala_id'] ?? 0),    'Conflito de sala neste horário.'],
        ];
        $place = implode(',', array_fill(0, count($excluir), '?'));

        foreach ($checks as [$campo, $valor, $msg]) {
            if (!$valor) continue;
            $conflito = Database::fetchOne(
                "SELECT 1 FROM horarios
                 WHERE geracao_id=? AND {$campo}=? AND dia_semana=? AND id NOT IN ({$place})
                 AND hora_inicio < ? AND hora_fim > ? LIMIT 1",
                array_merge([(int)$h['geracao_id'], $valor, $dia], $excluir, [$fim, $ini])
            );
            if ($conflito) return $msg;
        }

        return null;
    }

    // ── Clonar atribuições + grade de outro semestre ──────────────
    public function clonarAtribuicoes(string $id): void
    {
        $destinoId = (int)$id;
        $origemId  = (int)$this->post('origem_id', 0);

        $destino = Database::fetchOne("SELECT * FROM semestres WHERE id=?", [$destinoId]);
        $origem  = Database::fetchOne("SELECT * FROM semestres WHERE id=?", [$origemId]);
        if (!$destino || !$origem || $destinoId === $origemId) {
            $this->flash('danger', 'Semestre de origem inválido.');
            $this->redirect('/horarios');
            return;
        }

        // Disciplinas ativas e ofertadas no semestre de destino
        $oferta = (int)$destino['semestre'];

        Database::beginTransaction();
        try {
            Database::query("DELETE FROM semestre_atribuicoes WHERE semestre_id=?", [$destinoId]);

            // Atribuições de quem NÃO leciona no destino (inativo ou com "ativo
            // até" anterior) não são levadas: a disciplina chega sem professor.
            // Os slots restantes são renumerados 1..n — o gerador divide os
            // encontros por slot, e um buraco no slot 1 mudaria a divisão.
            $condDestino = Professor::condNoSemestre('p', 'sem');
            $levar = Database::fetchAll(
                "SELECT sa.disciplina_id, sa.professor_id, {$condDestino} AS leciona
                 FROM semestre_atribuicoes sa
                 JOIN disciplinas d ON d.id = sa.disciplina_id
                 JOIN professores p ON p.id = sa.professor_id
                 JOIN semestres sem ON sem.id = ?
                 WHERE sa.semestre_id = ? AND d.ativo = 1
                   AND (d.semestre_oferta & ?) > 0
                 ORDER BY sa.disciplina_id, sa.slot",
                [$destinoId, $origemId, $oferta]
            );
            $proxSlot = [];
            $foraPeriodo = []; // nomes de quem ficou de fora
            foreach ($levar as $a) {
                if (!(int)$a['leciona']) {
                    $foraPeriodo[(int)$a['professor_id']] = true;
                    continue;
                }
                $did  = (int)$a['disciplina_id'];
                $slot = $proxSlot[$did] = ($proxSlot[$did] ?? 0) + 1;
                Database::query(
                    "INSERT INTO semestre_atribuicoes (semestre_id, disciplina_id, professor_id, slot)
                     VALUES (?, ?, ?, ?)",
                    [$destinoId, $did, (int)$a['professor_id'], $slot]
                );
            }
            $qtd = (int) Database::fetchValue(
                "SELECT COUNT(*) FROM semestre_atribuicoes WHERE semestre_id=?", [$destinoId]
            );

            // Sala por disciplina: tabela própria (semestre_disciplina_salas),
            // independente de professor — copiada à parte da atribuição acima.
            Database::query("DELETE FROM semestre_disciplina_salas WHERE semestre_id=?", [$destinoId]);
            Database::query(
                "INSERT INTO semestre_disciplina_salas (semestre_id, disciplina_id, sala_id)
                 SELECT ?, sds.disciplina_id, sds.sala_id
                 FROM semestre_disciplina_salas sds
                 JOIN disciplinas d ON d.id = sds.disciplina_id
                 WHERE sds.semestre_id = ? AND d.ativo = 1
                   AND (d.semestre_oferta & ?) > 0",
                [$destinoId, $origemId, $oferta]
            );

            // A grade do destino sempre é substituída: manter a antiga deixaria
            // horários apontando para atribuições que acabaram de ser trocadas.
            Database::query("DELETE FROM geracoes WHERE semestre_id=?", [$destinoId]);

            $gerOrigem = Database::fetchOne(
                "SELECT * FROM geracoes WHERE semestre_id=? ORDER BY id DESC LIMIT 1", [$origemId]
            );
            $novaGeracaoId = null;
            if ($gerOrigem) {
                $agora = date('Y-m-d H:i:s');
                Database::query(
                    "INSERT INTO geracoes (semestre_id, descricao, status, configuracao, log, created_at, finished_at)
                     VALUES (?, ?, 'concluido', ?, ?, ?, ?)",
                    [
                        $destinoId,
                        $destino['semestre'] . 'º Semestre / ' . $destino['ano'],
                        $gerOrigem['configuracao'],
                        "Grade copiada do {$origem['semestre']}º Semestre/{$origem['ano']}.",
                        $agora,
                        $agora,
                    ]
                );
                $novaGeracaoId = (int) Database::lastInsertId();

                Database::query(
                    "INSERT INTO horarios
                     (geracao_id, disciplina_id, turma_id, professor_id, sala_id, dia_semana, hora_inicio, hora_fim)
                     SELECT ?, h.disciplina_id, h.turma_id, h.professor_id, h.sala_id,
                            h.dia_semana, h.hora_inicio, h.hora_fim
                     FROM horarios h
                     JOIN disciplinas d ON d.id = h.disciplina_id
                     WHERE h.geracao_id = ? AND d.ativo = 1
                       AND (d.semestre_oferta & ?) > 0",
                    [$novaGeracaoId, (int)$gerOrigem['id'], $oferta]
                );

                // Recontagem: o filtro de oferta pode descartar parte da origem
                $agendadas = (int) Database::fetchValue(
                    "SELECT COUNT(*) FROM horarios WHERE geracao_id=? AND dia_semana >= 1", [$novaGeracaoId]
                );
                $noLimbo = (int) Database::fetchValue(
                    "SELECT COUNT(*) FROM horarios WHERE geracao_id=? AND dia_semana = 0", [$novaGeracaoId]
                );
                Database::query(
                    "UPDATE geracoes SET total_atividades=?, atividades_agendadas=?, atividades_falhas=?, status=?
                     WHERE id=?",
                    [$agendadas + $noLimbo, $agendadas, $noLimbo, $noLimbo > 0 ? 'parcial' : 'concluido', $novaGeracaoId]
                );
            }

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            $this->flash('danger', 'Erro ao copiar semestre: ' . $e->getMessage());
            $this->redirect('/horarios');
            return;
        }

        $msg = "Copiado de {$origem['semestre']}º Semestre/{$origem['ano']}: {$qtd} atribuição(ões)";
        if ($novaGeracaoId) {
            $msg .= " e a grade ({$agendadas} aula(s)"
                  . ($noLimbo > 0 ? ", {$noLimbo} no limbo" : '') . '). Revise antes de usar.';
        } else {
            $msg .= '. A origem não tinha grade gerada — gere a deste semestre.';
        }

        if ($foraPeriodo) {
            $ids   = array_keys($foraPeriodo);
            $nomes = array_column(Database::fetchAll(
                "SELECT nome FROM professores WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                 ORDER BY nome",
                $ids
            ), 'nome');
            $msg .= ' Não foram levadas as atribuições de quem não leciona neste semestre ('
                  . implode(', ', $nomes) . '): essas disciplinas ficaram sem professor'
                  . ($novaGeracaoId ? ' — os horários delas na grade foram mantidos e passam ao professor que você atribuir.' : '.');
        }

        $this->flash($foraPeriodo ? 'warning' : 'success', $msg);
        $this->redirect('/horarios');
    }

    // ── Exportação Moodle (CSVs de importação em massa) ──────────
    public function verMoodle(string $id): void
    {
        $semestreId = (int)$id;
        $semestre   = Database::fetchOne("SELECT * FROM semestres WHERE id = ?", [$semestreId]);
        if (!$semestre) $this->redirect('/horarios');

        $diag = MoodleExporter::diagnostico($semestreId);

        // Turmas com disciplinas ofertadas no semestre (para os campos de categoria).
        $turmas = [];
        foreach ($diag['rows'] as $r) {
            $turmas[(int)$r['turma_id']] ??= [
                'turma_id'      => (int)$r['turma_id'],
                'serie_periodo' => $r['serie_periodo'],
                'curso_nome'    => $r['curso_nome'],
                'qtd'           => 0,
            ];
            $turmas[(int)$r['turma_id']]['qtd']++;
        }

        $this->render('horarios/moodle', [
            'semestre' => $semestre,
            'turmas'   => array_values($turmas),
            'diag'     => $diag,
            'flash'    => null,
        ]);
    }

    public function exportarMoodleDisciplinas(string $id): void
    {
        $semestreId = (int)$id;
        $semestre   = Database::fetchOne("SELECT * FROM semestres WHERE id = ?", [$semestreId]);
        if (!$semestre) $this->redirect('/horarios');

        $categorias = $this->post('categoria', []);
        $categorias = is_array($categorias) ? array_map('strval', $categorias) : [];

        $startdate = $this->formatarDataMoodle($this->post('startdate', ''));
        $enddate   = $this->formatarDataMoodle($this->post('enddate', ''));

        $arquivo = "moodle_disciplinas_{$semestre['ano']}_{$semestre['semestre']}";
        (new MoodleExporter())->disciplinasCSV($semestreId, $categorias, $startdate, $enddate, $arquivo);
        exit;
    }

    public function exportarMoodleProfessores(string $id): void
    {
        $semestreId = (int)$id;
        $semestre   = Database::fetchOne("SELECT * FROM semestres WHERE id = ?", [$semestreId]);
        if (!$semestre) $this->redirect('/horarios');

        $arquivo = "moodle_professores_{$semestre['ano']}_{$semestre['semestre']}";
        (new MoodleExporter())->professoresCSV($semestreId, $arquivo);
        exit;
    }

    // Converte AAAA-MM-DD (input date) para AA-MM-DD (formato do template Moodle do campus).
    private function formatarDataMoodle(string $data): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($data), $m)) return '';
        return substr($m[1], 2) . '-' . $m[2] . '-' . $m[3];
    }

    // ── Impressão: todos os horários agrupados por professor ─────
    public function imprimirProfessores(string $geracaoId): void
    {
        $this->renderAgenda((int)$geracaoId, 'professor');
    }

    public function imprimirSalas(string $geracaoId): void
    {
        $this->renderAgenda((int)$geracaoId, 'sala');
    }

    /**
     * Agrupa os horários da geração por professor ou por sala, no formato que a
     * página de agenda e o PDF consomem.
     *
     * @return array{0: array, 1: array}  [grupos, dias]
     */
    private function agruparPorEscopo(int $geracaoId, string $escopo): array
    {
        $horarios  = $this->semLimbo(Horario::porGeracao($geracaoId));
        $grupos    = [];
        $temSabado = false;

        foreach ($horarios as $h) {
            $nome = $escopo === 'sala'
                ? ($h['sala_nome'] ?: 'Sem sala definida')
                : $h['professor_nome'];

            $cor = $h['professor_cor'] ?: '#94a3b8';

            $grupos[$nome]['cor']     = $cor;
            $grupos[$nome]['cor_sec'] = $h['professor_cor_secundaria'] ?: $cor;
            $grupos[$nome]['dias'][(int)$h['dia_semana']][] = $h;
            if ((int)$h['dia_semana'] === 6) $temSabado = true;
        }

        ksort($grupos, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($grupos as &$g) {
            foreach ($g['dias'] as &$lista) {
                usort($lista, fn($a, $b) => strcmp($a['hora_inicio'], $b['hora_inicio']));
            }
            unset($lista);
        }
        unset($g);

        $dias = $temSabado
            ? [1=>'Segunda', 2=>'Terça', 3=>'Quarta', 4=>'Quinta', 5=>'Sexta', 6=>'Sábado']
            : [1=>'Segunda', 2=>'Terça', 3=>'Quarta', 4=>'Quinta', 5=>'Sexta'];

        return [$grupos, $dias];
    }

    /**
     * Página de impressão em formato AGENDA (aulas por dia), um bloco por
     * entidade e um por página. Serve professor e sala com o mesmo layout —
     * o que muda é só por qual campo os horários são agrupados.
     *
     * Não usa GradeLayout de propósito: aquela estrutura amarra turno e duração
     * de aula ao CURSO da turma, e um professor (ou sala) atravessa cursos com
     * turnos diferentes, o que não caberia numa única malha.
     */
    private function renderAgenda(int $geracaoId, string $escopo): void
    {
        $geracao = Database::fetchOne("SELECT * FROM geracoes WHERE id=?", [$geracaoId]);
        if (!$geracao) $this->redirect('/horarios');

        [$grupos, $dias] = $this->agruparPorEscopo($geracaoId, $escopo);

        $orientacao      = $this->get('orientacao') === 'portrait' ? 'portrait' : 'landscape';
        $tituloPagina    = $escopo === 'sala' ? 'Horários por Sala' : 'Horários por Professor';
        $rotuloEntidade  = $escopo === 'sala' ? 'sala(s)' : 'professor(es)';
        $autoAcao        = $this->get('acao', '');   // 'imprimir' | 'png' | ''

        // Página standalone (sem layout da aplicação)
        $base = BASE_PATH;
        require ROOT_PATH . '/app/Views/horarios/imprimir_agenda.php';
    }

    public function verificarConflitos(string $geracaoId): void
    {
        header('Content-Type: application/json');
        $geracaoId = (int)$geracaoId;
        $raw       = json_decode(file_get_contents('php://input'), true) ?? [];
        $texto     = trim($raw['disciplinas'] ?? '');

        $nomes = array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', $texto)))));
        if (count($nomes) < 2) {
            echo json_encode(['ok' => false, 'erro' => 'Informe ao menos duas disciplinas, uma por linha.']);
            return;
        }

        $diasNomes = [1=>'Segunda', 2=>'Terça', 3=>'Quarta', 4=>'Quinta', 5=>'Sexta', 6=>'Sábado'];

        $naoEncontradas = [];
        $semHorario     = [];
        $itens          = [];

        foreach ($nomes as $nome) {
            $discs = Database::fetchAll(
                "SELECT d.id, d.nome, t.serie_periodo, c.nome AS curso_nome
                 FROM disciplinas d
                 JOIN turmas t ON t.id = d.turma_id
                 JOIN cursos c ON c.id = d.curso_id
                 WHERE d.ativo = 1 AND LOWER(d.nome) = LOWER(?)",
                [$nome]
            );
            if (empty($discs)) {
                $naoEncontradas[] = $nome;
                continue;
            }
            foreach ($discs as $d) {
                $rotulo = $d['nome'] . ' (' . $d['curso_nome'] . ' – ' . $d['serie_periodo'] . ')';
                $hs = Database::fetchAll(
                    "SELECT dia_semana, hora_inicio, hora_fim FROM horarios
                     WHERE geracao_id = ? AND disciplina_id = ? AND dia_semana >= 1",
                    [$geracaoId, $d['id']]
                );
                if (empty($hs)) {
                    $semHorario[] = $rotulo;
                }
                $itens[] = ['rotulo' => $rotulo, 'nome' => $d['nome'], 'horarios' => $hs];
            }
        }

        // Conflito = sobreposição de horário no mesmo dia entre disciplinas diferentes
        $conflitos = [];
        $n = count($itens);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                // Mesmo nome em turmas diferentes = alternativas, não conflito
                if ($itens[$i]['nome'] === $itens[$j]['nome']) continue;

                foreach ($itens[$i]['horarios'] as $ha) {
                    foreach ($itens[$j]['horarios'] as $hb) {
                        if ((int)$ha['dia_semana'] !== (int)$hb['dia_semana']) continue;
                        if ($ha['hora_inicio'] < $hb['hora_fim'] && $hb['hora_inicio'] < $ha['hora_fim']) {
                            $conflitos[] = [
                                'a'         => $itens[$i]['rotulo'],
                                'b'         => $itens[$j]['rotulo'],
                                'dia'       => $diasNomes[(int)$ha['dia_semana']] ?? $ha['dia_semana'],
                                'horario_a' => substr($ha['hora_inicio'], 0, 5) . '–' . substr($ha['hora_fim'], 0, 5),
                                'horario_b' => substr($hb['hora_inicio'], 0, 5) . '–' . substr($hb['hora_fim'], 0, 5),
                            ];
                        }
                    }
                }
            }
        }

        echo json_encode([
            'ok'              => true,
            'possivel'        => empty($conflitos),
            'conflitos'       => $conflitos,
            'nao_encontradas' => $naoEncontradas,
            'sem_horario'     => $semHorario,
        ]);
    }

    // ── Exportações ───────────────────────────────────────────────

    /** Remove itens do limbo (dia_semana = 0) das exportações */
    private function semLimbo(array $horarios): array
    {
        return array_values(array_filter($horarios, fn($h) => (int)$h['dia_semana'] >= 1));
    }

    public function exportarCSV(string $geracaoId): void
    {
        $horarios = $this->semLimbo(Horario::porGeracao((int)$geracaoId));
        (new Exporter())->exportarCSV($horarios, "Horario_Geracao_{$geracaoId}");
    }

    public function exportarExcel(string $geracaoId): void
    {
        $horarios = $this->semLimbo(Horario::porGeracao((int)$geracaoId));
        (new Exporter())->exportarExcel($horarios, "Horario_Geracao_{$geracaoId}");
    }

    /**
     * Baixa a grade em PDF (uma turma por página), com as mesmas opções da
     * impressão: ?turmas=1,2,3 (vazio = todas) e ?orientacao=landscape|portrait.
     */
    public function exportarPDF(string $geracaoId): void
    {
        $geracaoId  = (int)$geracaoId;
        $escopo     = $this->get('escopo', 'turma');
        $orientacao = $this->get('orientacao') === 'portrait' ? 'portrait' : 'landscape';

        // Professor e sala saem em formato agenda; só turma usa a malha da grade.
        if ($escopo === 'professor' || $escopo === 'sala') {
            [$grupos, $dias] = $this->agruparPorEscopo($geracaoId, $escopo);
            $geracao = Database::fetchOne("SELECT descricao FROM geracoes WHERE id=?", [$geracaoId]);
            (new PdfExporter($orientacao))->gerarAgenda(
                $grupos, $dias,
                (string)($geracao['descricao'] ?? ''),
                'horarios_por_' . $escopo . '_' . date('Y-m-d')
            );
            return;
        }

        $grade  = GradeLayout::montar(Horario::porGeracao($geracaoId));
        $turmas = array_filter(array_map('intval', explode(',', (string)$this->get('turmas', ''))));
        if ($turmas) {
            $grade = array_intersect_key($grade, array_flip($turmas));
        }

        // Anotação da turma (fica fora do GradeLayout, que só conhece horários)
        foreach (Database::fetchAll(
            "SELECT turma_id, texto FROM anotacoes_turma WHERE geracao_id = ?", [$geracaoId]
        ) as $a) {
            $tid = (int)$a['turma_id'];
            if (isset($grade[$tid])) $grade[$tid]['anotacao'] = $a['texto'];
        }

        (new PdfExporter($orientacao))->gerar($grade, 'grade_horarios_' . date('Y-m-d'));
    }

    public function deletarGeracao(): void
    {
        $id         = (int)$this->post('id');
        $semestreId = (int)$this->post('semestre_id');
        if ($id) {
            Database::query("DELETE FROM geracoes WHERE id=?", [$id]);
            $this->flash('success', 'Geração removida.');
        }
        $this->redirect($semestreId ? '/horarios' : '/horarios');
    }
}
