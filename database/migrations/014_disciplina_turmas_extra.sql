-- Turmas que TAMBÉM assistem a uma disciplina (regra dura do gerador).
-- Caso real: progressão parcial no médio — quem reprovou em Matemática I /
-- Física I avança para a 2ª série e continua cursando essas disciplinas na
-- 1ª série. A aula ocupa também a turma vinculada: nenhuma aula dela pode
-- coincidir. Só cria a tabela; nada muda até alguém marcar um vínculo.
CREATE TABLE IF NOT EXISTS disciplina_turmas_extra (
    disciplina_id INTEGER NOT NULL,
    turma_id      INTEGER NOT NULL,
    PRIMARY KEY (disciplina_id, turma_id),
    FOREIGN KEY (disciplina_id) REFERENCES disciplinas(id) ON DELETE CASCADE,
    FOREIGN KEY (turma_id)      REFERENCES turmas(id)      ON DELETE CASCADE
);
