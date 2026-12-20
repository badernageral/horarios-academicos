<?php
$pageTitle = $disciplina ? 'Editar Disciplina' : 'Nova Disciplina';
$coresDisc = $config['cores_disciplinas'] ?? [];
$voltar    = $voltar ?? '/disciplinas';
?>

<div class="d-flex align-items-center mb-3">
  <a href="<?= $base . $voltar ?>" class="btn btn-sm btn-outline-secondary me-2"><i class="bi bi-arrow-left"></i></a>
  <h5 class="mb-0 fw-semibold"><?= $pageTitle ?></h5>
</div>

<form method="POST" action="<?= $base ?>/disciplinas/salvar">
  <?php if ($disciplina): ?>
  <input type="hidden" name="id" value="<?= $disciplina['id'] ?>">
  <?php endif; ?>
  <input type="hidden" name="voltar" value="<?= htmlspecialchars($voltar) ?>">

  <div class="row g-3">
    <div class="col-md-8">
      <div class="card border-0 shadow-sm">
        <div class="card-header bg-transparent fw-semibold">Dados da Disciplina</div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-8">
              <label class="form-label">Nome <span class="text-danger">*</span></label>
              <input type="text" name="nome" class="form-control"
                     value="<?= htmlspecialchars($disciplina['nome'] ?? '') ?>"
                     placeholder="Ex: Algoritmos" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Sigla <span class="text-danger">*</span></label>
              <input type="text" name="sigla" class="form-control"
                     value="<?= htmlspecialchars($disciplina['sigla'] ?? '') ?>"
                     placeholder="Ex: ALG" maxlength="20" required>
            </div>
            <div class="col-md-6">
              <label class="form-label">Turma <span class="text-danger">*</span></label>
              <select name="turma_id" id="turma_id" class="form-select" required>
                <option value="">Selecione...</option>
                <?php foreach ($turmas as $t): ?>
                <option value="<?= $t['id'] ?>"
                        data-curso="<?= $t['curso_id'] ?>"
                        data-duracao="<?= (int)$t['duracao_aula_minutos'] ?>"
                        data-progressao="<?= (int)($t['progressao_parcial'] ?? 0) ?>"
                        <?= ($disciplina['turma_id'] ?? '') == $t['id'] ? 'selected':'' ?>>
                  <?= htmlspecialchars($t['curso_nome'] . ' – ' . $t['serie_periodo']) ?>
                </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label">NDA</label>
              <?php // Vazio (NULL no banco) = "Qualquer NDA", que é o padrão —
                    // inclusive para as disciplinas que já existiam. ?>
              <select name="nda_id" class="form-select">
                <option value="">Qualquer NDA</option>
                <?php foreach ($ndas as $n): ?>
                <option value="<?= (int)$n['id'] ?>"
                        <?= (string)($disciplina['nda_id'] ?? '') === (string)$n['id'] ? 'selected' : '' ?>>
                  <?= htmlspecialchars($n['nome']) ?>
                </option>
                <?php endforeach; ?>
              </select>
              <div class="form-text">Deixe em “Qualquer NDA” se a disciplina não for de um núcleo específico.</div>
            </div>
            <div class="col-12">
              <label class="form-label">Oferta <span class="text-danger">*</span></label>
              <?php $oferta = (int)($disciplina['semestre_oferta'] ?? 3); ?>
              <div class="d-flex gap-3">
                <div class="form-check">
                  <input class="form-check-input" type="checkbox" name="semestre_1" id="semestre_1" value="1"
                         <?= ($oferta & 1) ? 'checked' : '' ?>>
                  <label class="form-check-label" for="semestre_1">1º Semestre</label>
                </div>
                <div class="form-check">
                  <input class="form-check-input" type="checkbox" name="semestre_2" id="semestre_2" value="1"
                         <?= ($oferta & 2) ? 'checked' : '' ?>>
                  <label class="form-check-label" for="semestre_2">2º Semestre</label>
                </div>
              </div>
              <div class="form-text">Marque ambos para disciplinas anuais.</div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="col-md-4">
      <div class="card border-0 shadow-sm">
        <div class="card-header bg-transparent fw-semibold">Carga Horária</div>
        <div class="card-body">
          <div class="alert alert-info small py-2 px-3 mb-3">
            <i class="bi bi-info-circle me-1"></i>
            Horários em <strong>tempo real (minutos)</strong> — sem períodos fixos.
          </div>

          <div class="mb-3">
            <label class="form-label">Número de Professores <span class="text-danger">*</span></label>
            <input type="number" name="qtd_professores" id="qtdProfessores"
                   class="form-control" min="1" max="10"
                   value="<?= (int)($disciplina['qtd_professores'] ?? 1) ?>" required>
            <div class="form-text">Quantos professores lecionam esta disciplina</div>
          </div>

          <div class="mb-3" id="blocoTurmasExtra">
            <?php $extras = $turmasExtra ?? []; ?>
            <label class="form-label">Também assistida por</label>
            <div class="border rounded p-2" style="max-height:9rem;overflow:auto">
              <?php foreach ($turmas as $t): if (!$t['ativo']) continue; ?>
              <?php $marcada = array_key_exists((int)$t['id'], $extras); ?>
              <div class="turma-extra" data-turma="<?= $t['id'] ?>" data-curso="<?= $t['curso_id'] ?>">
                <div class="form-check mb-0">
                  <input class="form-check-input" type="checkbox" name="turmas_extra[]"
                         value="<?= $t['id'] ?>" id="tx<?= $t['id'] ?>" <?= $marcada ? 'checked' : '' ?>>
                  <label class="form-check-label small" for="tx<?= $t['id'] ?>">
                    <?= htmlspecialchars($t['curso_nome'] . ' – ' . $t['serie_periodo']) ?>
                  </label>
                </div>
                <select name="turmas_extra_enc[<?= $t['id'] ?>]" class="form-select form-select-sm w-auto ms-4 mb-1 enc-extra<?= $marcada ? '' : ' d-none' ?>"
                        data-atual="<?= $marcada ? (int)($extras[(int)$t['id']] ?? 0) : 0 ?>"
                        title="Quantos encontros semanais esta turma assiste"></select>
              </div>
              <?php endforeach; ?>
            </div>
            <div class="form-text">Turmas com alunos que também cursam esta disciplina (ex.: progressão
              parcial — 2ª série cursando Matemática I). Regra do gerador: nenhuma aula dessas
              turmas coincide com esta — em todos os encontros ou só em quantos você escolher
              (o gerador decide quais).</div>
          </div>

          <div class="mb-3">
            <?php $pos = (int)($disciplina['posicao_dia'] ?? 0); ?>
            <label class="form-label">Posição no dia</label>
            <select name="posicao_dia" class="form-select">
              <option value="0" <?= $pos === 0 ? 'selected' : '' ?>>Qualquer horário</option>
              <option value="1" <?= $pos === 1 ? 'selected' : '' ?>>Sempre a primeira aula do dia</option>
              <option value="2" <?= $pos === 2 ? 'selected' : '' ?>>Sempre a última aula do dia</option>
            </select>
            <div class="form-text">Regra do gerador: a turma não tem nenhuma aula antes (primeira) ou
              depois (última) desta no mesmo dia. Ex.: Educação Física por último.</div>
          </div>

          <div class="mb-3">
            <label class="form-label">Encontros Semanais <span class="text-danger">*</span></label>
            <input type="number" name="qtd_encontros_semanais" id="qtdEncontros"
                   class="form-control" min="1" max="20"
                   value="<?= (int)($disciplina['qtd_encontros_semanais'] ?? 1) ?>" required>
            <div class="form-text">Quantas vezes por semana a disciplina ocorre</div>
          </div>

          <div class="mb-3">
            <label class="form-label">Aulas por Encontro <span class="text-danger">*</span></label>
            <input type="number" name="qtd_aulas" id="qtdAulas"
                   class="form-control" min="1" max="10"
                   value="<?= (int)($disciplina['qtd_aulas'] ?? 2) ?>" required>
            <div class="form-text" id="textoAula">
              <?php
                $durCurso = (int)($disciplina['duracao_aula_minutos'] ?? 0);
                echo $durCurso > 0
                  ? "Cada aula dura {$durCurso} min (definido no curso)"
                  : 'Selecione a turma para ver a duração da aula';
              ?>
            </div>
          </div>

          <div class="mb-3">
            <label class="form-label">Aulas EaD por Semana</label>
            <input type="number" name="qtd_aulas_ead" id="qtdAulasEad"
                   class="form-control" min="0" max="20"
                   value="<?= (int)($disciplina['qtd_aulas_ead'] ?? 0) ?>">
            <div class="form-text">Aulas a distância: contam na carga semanal, mas não ocupam horário na grade</div>
          </div>

          <div class="card bg-light border-0 p-2 text-center mb-3">
            <div class="small text-muted">Duração por encontro (presencial)</div>
            <div class="fw-bold" id="duracaoEncontroDisplay">—</div>
            <div class="small text-muted mt-1">Total semanal (relógio, presencial)</div>
            <div class="fw-bold fs-5" id="totalSemanal">—</div>
            <div class="small text-muted mt-1">Carga semanal (aulas)</div>
            <div class="fw-bold" id="totalAulasSemanal">—</div>
          </div>

          <div>
            <label class="form-label">Status</label>
            <select name="ativo" class="form-select">
              <option value="1" <?= ($disciplina['ativo'] ?? 1) == 1 ? 'selected':'' ?>>Ativa</option>
              <option value="0" <?= ($disciplina['ativo'] ?? 1) == 0 ? 'selected':'' ?>>Inativa</option>
            </select>
          </div>
        </div>
      </div>
    </div>

    <div class="col-12 d-flex gap-2">
      <button type="submit" class="btn btn-primary">
        <i class="bi bi-check-lg me-1"></i>Salvar
      </button>
      <a href="<?= $base . $voltar ?>" class="btn btn-outline-secondary">Cancelar</a>
    </div>
  </div>
</form>

<script>
function formatDur(min) {
  if (!min) return '—';
  const h = Math.floor(min / 60), m = min % 60;
  return min < 60 ? `${min}min` : (m > 0 ? `${h}h${m}min` : `${h}h`);
}

function recalcularTotal() {
  const enc      = parseInt(document.getElementById('qtdEncontros').value) || 0;
  const aulas    = parseInt(document.getElementById('qtdAulas').value) || 0;
  const ead      = parseInt(document.getElementById('qtdAulasEad').value) || 0;
  const sel      = document.querySelector('#turma_id option:checked');
  const durAula  = sel ? (parseInt(sel.dataset.duracao) || 0) : 0;
  const durEnc   = aulas * durAula;
  const total    = enc * durEnc;
  const aulasSem = enc * aulas + ead;
  document.getElementById('duracaoEncontroDisplay').textContent = formatDur(durEnc);
  document.getElementById('totalSemanal').textContent           = formatDur(total);
  document.getElementById('totalAulasSemanal').textContent      =
    aulasSem + ' aula' + (aulasSem === 1 ? '' : 's') + (ead > 0 ? ` (${ead} EaD)` : '');
  if (durAula > 0) {
    document.getElementById('textoAula').textContent = `Cada aula dura ${durAula} min (definido no curso)`;
  }
}

document.getElementById('qtdEncontros').addEventListener('input', recalcularTotal);
document.getElementById('qtdAulas').addEventListener('input', recalcularTotal);
document.getElementById('qtdAulasEad').addEventListener('input', recalcularTotal);
document.getElementById('turma_id').addEventListener('change', recalcularTotal);

// "Também assistida por": só em curso com progressão parcial, e só com as
// OUTRAS turmas do mesmo curso (as demais somem e são desmarcadas).
function ocultarTurmaPropria() {
  const opt     = document.querySelector('#turma_id option:checked');
  const propria = opt ? opt.value : '';
  const curso   = opt ? opt.dataset.curso : '';
  const libera  = !!(opt && opt.dataset.progressao === '1');
  document.getElementById('blocoTurmasExtra').classList.toggle('d-none', !libera);
  document.querySelectorAll('.turma-extra').forEach(div => {
    const fora = !libera || div.dataset.turma === propria || div.dataset.curso !== curso;
    div.classList.toggle('d-none', fora);
    if (fora) {
      div.querySelector('input').checked = false;
      div.querySelector('.enc-extra').classList.add('d-none');
    }
  });
}
document.getElementById('turma_id').addEventListener('change', ocultarTurmaPropria);
ocultarTurmaPropria();

// Quantos encontros a turma vinculada assiste: "todos" ou 1..(total-1).
function montarEncontrosExtra() {
  const total = parseInt(document.getElementById('qtdEncontros').value) || 1;
  document.querySelectorAll('.enc-extra').forEach(sel => {
    const atual = parseInt(sel.value || sel.dataset.atual) || 0;
    sel.innerHTML = '';
    sel.add(new Option('todos os encontros', '0'));
    for (let n = 1; n < total; n++) sel.add(new Option(n + (n === 1 ? ' encontro' : ' encontros'), String(n)));
    sel.value = (atual > 0 && atual < total) ? String(atual) : '0';
  });
}
document.getElementById('qtdEncontros').addEventListener('input', montarEncontrosExtra);
document.querySelectorAll('.turma-extra input[type=checkbox]').forEach(cb => cb.addEventListener('change', () => {
  cb.closest('.turma-extra').querySelector('.enc-extra').classList.toggle('d-none', !cb.checked);
}));
montarEncontrosExtra();
recalcularTotal();
</script>
