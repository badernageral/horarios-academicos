-- "Permite lacunas": professor que não se importa com dias de aula separados
-- (ex.: seg + qua). O gerador continua preferindo POUCOS dias para ele, mas
-- deixa de cobrar a distância entre os dias. 0 = comportamento atual (dias
-- seguidos), que é o de todo professor existente: só acrescenta a coluna.
ALTER TABLE professores ADD COLUMN permite_lacunas INTEGER NOT NULL DEFAULT 0;
