<?php // Semana completa de UM professor numa tabela só (grade.php com filtro de
      // professor). A posição é proporcional ao relógio, e não por linhas de slot:
      // cada curso tem malha própria (45/60 min, intervalos diferentes) e as
      // linhas não coincidiriam. Ver GradeLayout::montarPorProfessor().
      //
      // Espera: $agendaProf, $dias, $corSemProf, $anotacoesTurma
use App\Services\ColorHelper;
use App\Services\TimeHelper;

$ini   = $agendaProf['ini'];
$total = max(60, $agendaProf['fim'] - $ini);
// No papel, a semana inteira precisa caber na altura de uma folha.
$pmPrint = number_format(min(1.0, 770 / $total), 3, '.', '');
?>
<style>
/* --pm = pixels por minuto; toda a geometria sai dela, inclusive na impressão. */
.grade-prof { --pm: 1.45px; }
.grade-prof .prof-dia, .grade-prof td.prof-horas {
  position: relative;
  height: calc(<?= $total ?> * var(--pm));
  padding: 0;
}
.grade-prof .prof-dia {
  border: 1px solid #e2e8f0;
  /* Linha a cada hora. Não usar repeating-linear-gradient: o html2canvas o
     ignora e as linhas somem do PNG. */
  background: linear-gradient(to bottom, #e2e8f0 1px, #fff 1px) 0 0 / 100% calc(60 * var(--pm));
}
.grade-prof .prof-hora { position: absolute; left: 8px; }
/* Mesmas cores da linha de intervalo da grade por turma */
.grade-prof .prof-intervalo {
  position: absolute;
  left: 0; right: 0;
  top: calc(var(--ini) * var(--pm));
  height: calc(var(--dur) * var(--pm));
  display: flex; align-items: center; justify-content: center;
  background: #fef9c3;
  border: solid #fde68a; border-width: 1px 0;
  color: #92400e;
  font-size: 10px; font-style: italic; line-height: 1;
  white-space: nowrap; overflow: hidden;
}
.grade-prof .prof-dia > .disc-block {
  position: absolute;
  top: calc(var(--ini) * var(--pm) + 1px);
  height: calc(var(--dur) * var(--pm) - 2px);
}
@media print {
  .grade-prof { --pm: <?= $pmPrint ?>px; }
  /* grade.php zera o position da coluna de hora no papel; os rótulos dependem dele. */
  .grade-table.grade-prof td.prof-horas { position: relative !important; }
  .grade-prof .prof-intervalo { font-size: 8px; }
  /* Sigla e horário na mesma linha: em semana de 7h às 22h o bloco fica baixo. */
  .grade-prof .prof-dia .disc-block { white-space: nowrap; }
  .grade-prof .prof-dia .disc-block > div:not(.disc-faixa) { display: inline; }
}
</style>

<?php
// Mesmo bloco na semana e no limbo; muda só a posição.
$blocoProf = function (array $h, string $estilo, string $hora) use ($corSemProf): void {
    $cor    = $h['professor_cor'] ?: $corSemProf;
    $corSec = $h['professor_cor_secundaria'] ?: $cor;
    $txt    = ColorHelper::textoSobre($cor, 0.35);
    $turma  = $h['curso_nome'] . ' – ' . $h['turma_nome'];
    $dica   = $h['disciplina_nome'] . "\n" . $turma . ($h['sala_nome'] ? "\n" . $h['sala_nome'] : '');
    ?>
    <div class="disc-block" draggable="false" data-horario-id="<?= (int)$h['id'] ?>"
         title="<?= htmlspecialchars($dica) ?>"
         style="<?= $estilo ?>;background:linear-gradient(<?= $cor ?>59,<?= $cor ?>59),#fff;border-left:4px solid <?= $cor ?>">
      <div style="color:<?= $txt ?>;font-weight:700;font-size:12px;white-space:nowrap">
        <?= htmlspecialchars($h['disciplina_sigla'] ?: $h['disciplina_nome']) ?>
      </div>
      <div class="disc-hora" style="color:<?= $txt ?>;font-weight:700;font-size:12px">
        <?= $hora ?><span class="disc-nota"><?= htmlspecialchars($h['observacao'] ?? '') ?></span>
      </div>
      <div class="disc-faixa" style="background:<?= $corSec ?>;color:<?= ColorHelper::textoSobre($corSec) ?>">
        <?= htmlspecialchars($turma) ?>
      </div>
    </div>
    <?php
};
?>

<table class="grade-table grade-prof w-100">
  <colgroup>
    <col style="width:90px">
    <col><col><col><col><col>
  </colgroup>
  <thead>
    <tr class="grade-turma-header">
      <td colspan="6">
        <?= htmlspecialchars($agendaProf['nome']) ?>
        <?php foreach ($agendaProf['turmas'] as $tid => $nomeTurma): ?>
        <?php if (($anotacoesTurma[$tid] ?? '') !== ''): ?>
        <div class="turma-nota-prof fw-normal small">
          <?= htmlspecialchars($nomeTurma) ?>: <em><?= htmlspecialchars($anotacoesTurma[$tid]) ?></em>
        </div>
        <?php endif; ?>
        <?php endforeach; ?>
      </td>
    </tr>
    <tr>
      <th class="col-hora">Hora</th>
      <?php foreach ($dias as $dNome): ?><th><?= $dNome ?></th><?php endforeach; ?>
    </tr>
  </thead>
  <tbody>
    <?php if ($agendaProf['fim'] > $ini): ?>
    <tr>
      <td class="col-hora prof-horas">
        <?php for ($m = $ini; $m < $agendaProf['fim']; $m += 60): ?>
        <span class="prof-hora" style="top:calc(<?= $m - $ini ?> * var(--pm))"><?= TimeHelper::fromMinutes($m) ?></span>
        <?php endfor; ?>
      </td>
      <?php foreach ($dias as $dNum => $dNome): ?>
      <td class="prof-dia" data-dia="<?= $dNum ?>">
        <?php foreach ($agendaProf['intervalos'][$dNum] as $iv): ?>
        <div class="prof-intervalo" style="--ini:<?= $iv['ini'] - $ini ?>;--dur:<?= $iv['fim'] - $iv['ini'] ?>">
          <span><i class="bi bi-cup-hot"></i> Intervalo <?= TimeHelper::fromMinutes($iv['ini']) ?>–<?= TimeHelper::fromMinutes($iv['fim']) ?></span>
        </div>
        <?php endforeach; ?>
        <?php foreach ($agendaProf['dias'][$dNum] as $b) {
            $larg = 100 / $b['faixas'];
            $blocoProf(
                $b['h'],
                sprintf('--ini:%d;--dur:%d;left:calc(%.2F%% + 3px);width:calc(%.2F%% - 6px)',
                    $b['ini'] - $ini, $b['fim'] - $b['ini'], $b['faixa'] * $larg, $larg),
                TimeHelper::fromMinutes($b['ini']) . '–' . TimeHelper::fromMinutes($b['fim'])
            );
        } ?>
      </td>
      <?php endforeach; ?>
    </tr>
    <?php endif; ?>
    <?php if ($agendaProf['limbo']): ?>
    <tr class="limbo-row">
      <td class="col-hora" style="background:#f1f5f9;font-size:10px;font-weight:600">
        <i class="bi bi-inbox"></i> Limbo
      </td>
      <td colspan="5" class="limbo-zone">
        <div class="limbo-itens">
          <?php foreach ($agendaProf['limbo'] as $h) $blocoProf($h, '', ''); ?>
        </div>
      </td>
    </tr>
    <?php endif; ?>
  </tbody>
</table>
