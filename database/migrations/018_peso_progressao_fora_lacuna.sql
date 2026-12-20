-- Progressão parcial: quando a turma vinculada tem turno bloqueado (lacuna)
-- no horário do curso, a aula de progressão deve cair nele.
INSERT OR IGNORE INTO configuracoes_soft (chave, nome, valor, descricao) VALUES
('progressao_fora_lacuna', 'Progressão Fora da Lacuna', 12000.0,
 'Penalidade por encontro de progressão parcial fora do turno bloqueado (lacuna) da turma vinculada, quando ela tem um — ex.: 2ª série sem aula na quarta de manhã para cursar Matemática I');
