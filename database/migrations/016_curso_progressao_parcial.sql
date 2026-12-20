-- Curso com progressão parcial (ex.: médio: quem reprova em Matemática I
-- avança e continua cursando-a na série anterior). Só disciplinas de curso
-- com a flag mostram/usam "Também assistida por" (disciplina_turmas_extra).
-- 0 para todos: quem já usa o vínculo precisa ligar a flag no curso.
ALTER TABLE cursos ADD COLUMN progressao_parcial INTEGER NOT NULL DEFAULT 0;
