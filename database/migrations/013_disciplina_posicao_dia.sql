-- Posição da disciplina no dia da turma (regra dura do gerador):
--   0 = qualquer · 1 = primeira aula do dia · 2 = última aula do dia
-- Ex.: Educação Física do médio sempre por último (nada da turma depois dela).
-- 0 é o comportamento de toda disciplina existente: só acrescenta a coluna.
ALTER TABLE disciplinas ADD COLUMN posicao_dia INTEGER NOT NULL DEFAULT 0;
