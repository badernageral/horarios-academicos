-- Turno "evitar" na turma + pesos do gerador para ele e para aula que
-- atravessa o almoço.
--
-- disponibilidade_turma ganha `estado`, como disponibilidade_professor:
--   1 = pode (verde) · 2 = evitar (amarelo, só se precisar) · ausência = bloqueado.
-- Toda linha existente vira 1 (pode), que é exatamente o que ela significava:
-- nenhuma turma muda de comportamento até alguém marcar um amarelo.
ALTER TABLE disponibilidade_turma ADD COLUMN estado INTEGER NOT NULL DEFAULT 1;

-- Pesos novos (aparecem no formulário de geração). Valores = defaults do
-- ScheduleGenerator, calibrados por simulação a seco com os dados reais.
INSERT OR IGNORE INTO configuracoes_soft (chave, nome, valor, descricao) VALUES
('turno_evitar_turma', 'Turno a Evitar da Turma', 500.0,
 'Penalidade por AULA num turno marcado como "evitar" (amarelo) na turma: usa esse turno só no que não couber nos outros'),
('atravessar_almoco',  'Aula Atravessando o Almoço', 6000.0,
 'Penalidade por encontro que atravessa o intervalo entre dois turnos (almoço/jantar), em qualquer turma');
