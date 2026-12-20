-- Quantos encontros semanais da disciplina a turma vinculada assiste.
-- NULL = todos (comportamento da 014). Ex.: progressão parcial só em 1 dos
-- 2 encontros de Matemática I — o gerador escolhe qual fica livre na 2ª série.
ALTER TABLE disciplina_turmas_extra ADD COLUMN encontros INTEGER;
