-- Pesos do vão de progressão parcial na turma vinculada (S10 do gerador):
-- por encontro de progressão, turno da turma inteiro livre = 0.
INSERT OR IGNORE INTO configuracoes_soft (chave, nome, valor, descricao) VALUES
('progressao_meio',  'Vão de Progressão no Meio do Turno', 3000.0,
 'Penalidade quando a aula de progressão parcial deixa, na turma vinculada, um vão ENTRE aulas da própria turma no mesmo turno'),
('progressao_ponta', 'Vão de Progressão na Ponta do Turno', 800.0,
 'Penalidade quando o vão fica no começo ou no fim do turno da turma vinculada (ideal: o turno inteiro sem aula própria)');
