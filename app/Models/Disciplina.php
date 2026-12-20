<?php

namespace App\Models;

use App\Core\Database;

class Disciplina extends BaseModel
{
    protected static string $table = 'disciplinas';

    /** [turma_id] = encontros assistidos (null = todos) das turmas que também assistem. */
    public static function turmasExtra(int $disciplinaId): array
    {
        $map = [];
        foreach (Database::fetchAll(
            "SELECT turma_id, encontros FROM disciplina_turmas_extra WHERE disciplina_id = ?", [$disciplinaId]
        ) as $r) {
            $map[(int)$r['turma_id']] = $r['encontros'] === null ? null : (int)$r['encontros'];
        }
        return $map;
    }

    /** [disciplina_id] = ['1º série', ...] — para a listagem, numa consulta só. */
    public static function turmasExtraTodas(): array
    {
        $map = [];
        foreach (Database::fetchAll(
            "SELECT x.disciplina_id, x.encontros, t.serie_periodo
             FROM disciplina_turmas_extra x JOIN turmas t ON t.id = x.turma_id
             JOIN disciplinas dx ON dx.id = x.disciplina_id JOIN cursos cx ON cx.id = dx.curso_id AND cx.progressao_parcial = 1
             ORDER BY t.serie_periodo"
        ) as $r) {
            $map[(int)$r['disciplina_id']][] = $r['serie_periodo']
                . ($r['encontros'] !== null ? ' (' . (int)$r['encontros'] . ' enc.)' : '');
        }
        return $map;
    }

    /**
     * Substitui as turmas extras da disciplina (a própria turma é ignorada).
     * $encontros[turma_id] = quantos encontros ela assiste; vazio, 0 ou >= o
     * total da disciplina = todos (NULL).
     */
    public static function salvarTurmasExtra(int $disciplinaId, int $turmaPropria, array $turmaIds, array $encontros = []): void
    {
        $total = (int)(Database::fetchValue(
            "SELECT qtd_encontros_semanais FROM disciplinas WHERE id = ?", [$disciplinaId]
        ) ?: 0);
        Database::query("DELETE FROM disciplina_turmas_extra WHERE disciplina_id = ?", [$disciplinaId]);
        foreach (array_unique(array_map('intval', $turmaIds)) as $tid) {
            if ($tid <= 0 || $tid === $turmaPropria) continue;
            $n = (int)($encontros[$tid] ?? 0);
            Database::query(
                "INSERT OR IGNORE INTO disciplina_turmas_extra (disciplina_id, turma_id, encontros) VALUES (?, ?, ?)",
                [$disciplinaId, $tid, ($n > 0 && $n < $total) ? $n : null]
            );
        }
    }

    public static function allComRelacoes(string $sort = 'nome', string $dir = 'asc'): array
    {
        $map = [
            'nome'                   => 'd.nome',
            'sigla'                  => 'd.sigla',
            'curso_nome'             => 'c.nome',
            'turma_nome'             => 't.serie_periodo',
            'qtd_encontros_semanais' => 'd.qtd_encontros_semanais',
            // NULL (= "Qualquer NDA") vai para o fim na ordenação crescente
            'nda_nome'               => 'n.nome IS NULL, n.nome',
        ];
        $col = $map[$sort] ?? 'd.nome';
        $dir = $dir === 'desc' ? 'DESC' : 'ASC';
        // Nome sempre desempata, para não sobrar ordem arbitrária dentro do
        // mesmo NDA (ou de qualquer outro critério de ordenação escolhido).
        $ordem = $col === 'd.nome' ? "{$col} {$dir}" : "{$col} {$dir}, d.nome ASC";
        return Database::fetchAll(
            "SELECT d.*,
                    c.nome AS curso_nome,
                    c.duracao_aula_minutos,
                    t.serie_periodo AS turma_nome,
                    n.nome AS nda_nome
             FROM disciplinas d
             JOIN cursos c ON c.id = d.curso_id
             JOIN turmas t ON t.id = d.turma_id
             LEFT JOIN ndas n ON n.id = d.nda_id
             WHERE d.ativo = 1
             ORDER BY {$ordem}"
        );
    }

    public static function findComRelacoes(int $id): array|false
    {
        return Database::fetchOne(
            "SELECT d.*,
                    c.nome AS curso_nome,
                    c.duracao_aula_minutos,
                    t.serie_periodo AS turma_nome,
                    c.turno_inicio, c.turno_fim
             FROM disciplinas d
             JOIN cursos c ON c.id = d.curso_id
             JOIN turmas t ON t.id = d.turma_id
             WHERE d.id = ?",
            [$id]
        );
    }

    public static function porTurma(int $turmaId): array
    {
        return Database::fetchAll(
            "SELECT d.*, p.nome AS professor_nome
             FROM disciplinas d
             LEFT JOIN professores p ON p.id = d.professor_id
             WHERE d.turma_id = ? AND d.ativo = 1
             ORDER BY d.nome",
            [$turmaId]
        );
    }


    public static function duracaoEncontroMinutos(array $disciplina): int
    {
        return (int)$disciplina['qtd_aulas'] * (int)$disciplina['duracao_aula_minutos'];
    }

    public static function totalMinutosSemanal(array $disciplina): int
    {
        return (int)$disciplina['qtd_encontros_semanais'] * self::duracaoEncontroMinutos($disciplina);
    }
}
