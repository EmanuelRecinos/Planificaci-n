<?php
// index.php
// -----------------------------------------------------------
// Planificador de CPU - Algoritmos: FCFS/FIFO, SJF, SPN, SRT, RR, Realimentación (MLFQ)
// Autor: (tu nombre)
// -----------------------------------------------------------

function sanitize($v) { return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }

function normalize_input($names, $arrivals, $bursts) {
    $procs = [];
    for ($i=0; $i<count($names); $i++) {
        $name = trim($names[$i] ?? "");
        if ($name === "") $name = "P".($i+1);
        $at = is_numeric($arrivals[$i] ?? null) ? (int)$arrivals[$i] : 0;
        $bt = is_numeric($bursts[$i] ?? null) ? (int)$bursts[$i] : 0;
        if ($bt < 0) $bt = 0;
        if ($at < 0) $at = 0;
        if ($bt === 0) continue; // ignorar ráfagas 0
        $procs[] = [
            'id' => $i,
            'name' => $name,
            'arrival' => $at,
            'burst' => $bt,
        ];
    }
    // ordenar por llegada y luego por nombre para consistencia
    usort($procs, function($a,$b){
        if ($a['arrival'] === $b['arrival']) return strcmp($a['name'],$b['name']);
        return $a['arrival'] <=> $b['arrival'];
    });
    return $procs;
}

function build_result_template($procs) {
    $res = [];
    foreach ($procs as $p) {
        $res[$p['name']] = [
            'arrival' => $p['arrival'],
            'burst'   => $p['burst'],
            'start'   => null,          // primer inicio (para Response Time)
            'finish'  => null,          // tiempo de finalización
            'segments'=> [],            // para Gantt: [start, end]
        ];
    }
    return $res;
}

function finalize_metrics(&$res) {
    $totals = ['waiting'=>0,'turnaround'=>0,'response'=>0];
    $n = count($res);
    foreach ($res as $name => &$r) {
        $r['turnaround'] = $r['finish'] - $r['arrival'];
        $r['waiting']    = $r['turnaround'] - $r['burst'];
        $r['response']   = ($r['start'] !== null) ? ($r['start'] - $r['arrival']) : 0;
        $totals['waiting']    += $r['waiting'];
        $totals['turnaround'] += $r['turnaround'];
        $totals['response']   += $r['response'];
    }
    return [
        'avg_waiting'    => $n ? $totals['waiting']/$n : 0,
        'avg_turnaround' => $n ? $totals['turnaround']/$n : 0,
        'avg_response'   => $n ? $totals['response']/$n : 0,
    ];
}

function segments_to_gantt($res) {
    // Gantt como lista de [name, start, end]
    $g = [];
    foreach ($res as $name => $r) {
        foreach ($r['segments'] as $seg) {
            $g[] = ['name'=>$name, 'start'=>$seg[0], 'end'=>$seg[1]];
        }
    }
    // ordenar por inicio
    usort($g, fn($a,$b) => $a['start'] <=> $b['start']);
    return $g;
}

// ----------------- Algoritmos ------------------

function fcfs($procs) {
    $res = build_result_template($procs);
    $t = 0;
    foreach ($procs as $p) {
        if ($t < $p['arrival']) $t = $p['arrival'];
        $start = $t;
        $end = $start + $p['burst'];
        if ($res[$p['name']]['start'] === null) $res[$p['name']]['start'] = $start;
        $res[$p['name']]['segments'][] = [$start, $end];
        $res[$p['name']]['finish'] = $end;
        $t = $end;
    }
    $avg = finalize_metrics($res);
    return [$res, $avg, segments_to_gantt($res)];
}

// SJF / SPN (no expulsivo): elegir el de menor ráfaga entre los llegados
function sjf_spn($procs) {
    $res = build_result_template($procs);
    $t = 0; $done = [];
    $remaining = $procs;
    while (count($done) < count($procs)) {
        // procesos disponibles
        $avail = array_values(array_filter($remaining, fn($p)=>$p['arrival'] <= $t));
        if (empty($avail)) {
            // saltar al próximo arribo
            $t = min(array_map(fn($p)=>$p['arrival'], $remaining));
            $avail = array_values(array_filter($remaining, fn($p)=>$p['arrival'] <= $t));
        }
        // tomar el de menor burst
        usort($avail, fn($a,$b)=>($a['burst'] === $b['burst']) ? ($a['arrival'] <=> $b['arrival']) : ($a['burst'] <=> $b['burst']));
        $p = $avail[0];
        // ejecutar completo
        $start = $t;
        $end = $start + $p['burst'];
        if ($res[$p['name']]['start'] === null) $res[$p['name']]['start'] = $start;
        $res[$p['name']]['segments'][] = [$start,$end];
        $res[$p['name']]['finish'] = $end;
        $t = $end;
        // remover de remaining
        $remaining = array_values(array_filter($remaining, fn($x)=>$x['name'] !== $p['name']));
        $done[] = $p['name'];
    }
    $avg = finalize_metrics($res);
    return [$res, $avg, segments_to_gantt($res)];
}

// SRT (Shortest Remaining Time) expulsivo por unidad de tiempo
function srt($procs) {
    $res = build_result_template($procs);
    $remain = [];
    foreach ($procs as $p) $remain[$p['name']] = $p['burst'];
    $t = 0; $completed = 0; $n = count($procs);
    $current = null; $current_start = null;

    // obtener primer tiempo relevante
    $t = min(array_map(fn($p)=>$p['arrival'],$procs));

    while ($completed < $n) {
        // disponibles a t
        $avail = array_values(array_filter($procs, fn($p)=>$p['arrival'] <= $t && $remain[$p['name']] > 0));
        if (empty($avail)) {
            $t = min(array_map(fn($p)=>$p['arrival'], array_filter($procs, fn($p)=>$remain[$p['name']]>0)));
            $avail = array_values(array_filter($procs, fn($p)=>$p['arrival'] <= $t && $remain[$p['name']] > 0));
        }
        // elegir menor restante
        usort($avail, fn($a,$b)=>($remain[$a['name']] === $remain[$b['name']]) ? ($a['arrival'] <=> $b['arrival']) : ($remain[$a['name']] <=> $remain[$b['name']]));
        $p = $avail[0];

        if ($current !== $p['name']) {
            // cerrar segmento anterior
            if ($current !== null && $current_start !== null && $current_start < $t) {
                $res[$current]['segments'][] = [$current_start, $t];
            }
            // abrir nuevo
            $current = $p['name'];
            $current_start = $t;
            if ($res[$current]['start'] === null) $res[$current]['start'] = $t;
        }

        // correr 1 unidad
        $t += 1;
        $remain[$current] -= 1;

        if ($remain[$current] === 0) {
            // cerrar segmento final
            $res[$current]['segments'][] = [$current_start, $t];
            $res[$current]['finish'] = $t;
            $current = null;
            $current_start = null;
            $completed += 1;
        }
    }
    $avg = finalize_metrics($res);
    return [$res, $avg, segments_to_gantt($res)];
}

// Round Robin con arribos, quantum Q
function rr($procs, $Q=2) {
    $res = build_result_template($procs);
    $remain = [];
    foreach ($procs as $p) $remain[$p['name']] = $p['burst'];

    $t = min(array_map(fn($p)=>$p['arrival'],$procs));
    $queue = []; // nombres
    $arrivals_map = [];
    foreach ($procs as $p) $arrivals_map[$p['name']] = $p['arrival'];

    // cargar iniciales
    foreach ($procs as $p) if ($p['arrival'] == $t) $queue[] = $p['name'];
    $done = 0;

    while ($done < count($procs)) {
        if (empty($queue)) {
            // saltar al próximo arribo
            $next_t = min(array_map(fn($n)=>$arrivals_map[$n], array_filter(array_keys($arrivals_map), fn($n)=>$remain[$n]>0)));
            $t = $next_t;
            foreach ($procs as $p) if ($p['arrival'] == $t && $remain[$p['name']]>0) $queue[] = $p['name'];
            continue;
        }
        $pname = array_shift($queue);
        if ($remain[$pname] <= 0) continue; // ya terminó

        $slice = min($Q, $remain[$pname]);
        $start = $t;
        if ($res[$pname]['start'] === null) $res[$pname]['start'] = $start;
        $end = $start;

        for ($i=0; $i<$slice; $i++) {
            $end += 1;
            // llegan procesos en este tiempo
            foreach ($procs as $p) {
                if ($p['arrival'] > $t && $p['arrival'] <= $end && $remain[$p['name']] > 0 && !in_array($p['name'],$queue,true)) {
                    $queue[] = $p['name'];
                }
            }
        }

        $res[$pname]['segments'][] = [$start, $end];
        $remain[$pname] -= $slice;
        $t = $end;

        if ($remain[$pname] > 0) {
            // recolocar al final
            $queue[] = $pname;
        } else {
            $res[$pname]['finish'] = $t;
            $done += 1;
        }

        // por si llegan justo al final y no fueron agregados
        foreach ($procs as $p) {
            if ($p['arrival'] == $t && $remain[$p['name']] > 0 && !in_array($p['name'],$queue,true)) {
                $queue[] = $p['name'];
            }
        }
    }

    $avg = finalize_metrics($res);
    return [$res, $avg, segments_to_gantt($res)];
}

// Realimentación (MLFQ) simple: 3 colas con Q1=2, Q2=4, Q3=FCFS
function mlfq($procs, $q1=2, $q2=4) {
    $res = build_result_template($procs);
    $remain = [];
    foreach ($procs as $p) $remain[$p['name']] = $p['burst'];

    $t = min(array_map(fn($p)=>$p['arrival'],$procs));
    $Q1=[]; $Q2=[]; $Q3=[];
    $arrival = []; foreach ($procs as $p) $arrival[$p['name']] = $p['arrival'];
    $level = [];   foreach ($procs as $p) $level[$p['name']] = 1; // todos inician en Q1

    // ingresar los de arranque
    foreach ($procs as $p) if ($p['arrival'] == $t) $Q1[] = $p['name'];

    $done = 0;
    while ($done < count($procs)) {
        // si todas vacías, saltar al próximo arribo
        if (empty($Q1) && empty($Q2) && empty($Q3)) {
            $next_t = min(array_map(fn($n)=>$arrival[$n], array_filter(array_keys($arrival), fn($n)=>$remain[$n]>0)));
            $t = $next_t;
            foreach ($procs as $p) if ($p['arrival'] == $t && $remain[$p['name']]>0) $Q1[] = $p['name'];
            continue;
        }

        // seleccionar cola
        $from = null; $quantum = null;
        if (!empty($Q1)) { $from = &$Q1; $quantum = $q1; }
        elseif (!empty($Q2)) { $from = &$Q2; $quantum = $q2; }
        else { $from = &$Q3; $quantum = PHP_INT_MAX; }

        $pname = array_shift($from);
        if ($remain[$pname] <= 0) continue;

        $slice = min($quantum, $remain[$pname]);
        $start = $t;
        if ($res[$pname]['start'] === null) $res[$pname]['start'] = $start;
        $end = $start;

        for ($i=0; $i<$slice; $i++) {
            $end += 1;

            // preempción por llegada a cola de mayor prioridad:
            // si estamos en Q2/Q3 y aparece un nuevo arribo, este entra a Q1.
            foreach ($procs as $p) {
                if ($p['arrival'] > $t && $p['arrival'] <= $end && $remain[$p['name']] > 0) {
                    $Q1[] = $p['name']; // siempre a Q1
                }
            }

            // Si estamos en Q3 (FCFS) y llega algo a Q1, interrumpimos al final de esta unidad
            if ($quantum === PHP_INT_MAX && !empty($Q1)) {
                // cortamos después de esta unidad
                $i = $slice; // terminar slice
                break;
            }
            // Si estamos en Q2 y llega algo a Q1, también conviene preemptar al terminar la unidad actual
            if ($quantum === $q2 && !empty($Q1)) {
                $i = $slice;
                break;
            }
        }

        $res[$pname]['segments'][] = [$start,$end];
        $remain[$pname] -= ($end - $start);
        $t = $end;

        if ($remain[$pname] > 0) {
            // democión si agotó quantum en Q1/Q2 (si fue preemptado por llegada no lo consideramos "agotó")
            if ($quantum !== PHP_INT_MAX && ($end - $start) >= $quantum) {
                $level[$pname] = min(3, $level[$pname] + 1);
            }
            // reinsertar según nivel actual
            if ($level[$pname] == 1) $Q1[] = $pname;
            elseif ($level[$pname] == 2) $Q2[] = $pname;
            else $Q3[] = $pname;
        } else {
            $res[$pname]['finish'] = $t;
            $done += 1;
        }

        // inyectar arribos exactos al final
        foreach ($procs as $p) {
            if ($p['arrival'] == $t && $remain[$p['name']] > 0) {
                $Q1[] = $p['name'];
            }
        }
    }

    $avg = finalize_metrics($res);
    return [$res, $avg, segments_to_gantt($res)];
}

// ----------- Control de POST y datos por defecto -------------
$default_names   = ["P1","P2","P3","P4","P5"];
$default_arrival = [0,1,2,3,4];
$default_burst   = [5,3,8,6,2];

$selAlgo   = $_POST['algoritmo']   ?? 'FCFS';
$quantum   = isset($_POST['quantum']) ? (int)$_POST['quantum'] : 2;
$names     = $_POST['name']   ?? $default_names;
$arrivals  = $_POST['arrival']?? $default_arrival;
$bursts    = $_POST['burst']  ?? $default_burst;

$procs = normalize_input($names, $arrivals, $bursts);
$result = null; $avg=null; $gantt=null;

if (!empty($procs)) {
    switch ($selAlgo) {
        case 'FCFS':
        case 'FIFO':
            [$result,$avg,$gantt] = fcfs($procs);
            break;
        case 'SJF':
        case 'SPN':
            [$result,$avg,$gantt] = sjf_spn($procs);
            break;
        case 'SRT':
            [$result,$avg,$gantt] = srt($procs);
            break;
        case 'RR':
            $quantum = max(1,$quantum);
            [$result,$avg,$gantt] = rr($procs, $quantum);
            break;
        case 'MLFQ':
            // Realimentación
            $q1 = max(1, isset($_POST['q1']) ? (int)$_POST['q1'] : 2);
            $q2 = max(1, isset($_POST['q2']) ? (int)$_POST['q2'] : 4);
            [$result,$avg,$gantt] = mlfq($procs, $q1, $q2);
            break;
        default:
            [$result,$avg,$gantt] = fcfs($procs);
            $selAlgo = 'FCFS';
    }
}
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <title>Algoritmos de Planificación - PHP</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <!-- Bootstrap 5 -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <!-- Iconos -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <style>
    :root {
      --brand: #2563eb;
      --grad1: #0ea5e9;
      --grad2: #6366f1;
      --soft-bg: #0f172a;
    }
    body {
      background: radial-gradient(1200px 600px at 10% 10%, rgba(99,102,241,.15), transparent),
                  radial-gradient(1000px 500px at 90% 20%, rgba(14,165,233,.12), transparent),
                  linear-gradient(180deg, #0b1020, #0b1020 60%, #0a0f1f);
      color: #e2e8f0;
      min-height: 100vh;
    }
    .brand-title {
      background: linear-gradient(90deg, var(--grad1), var(--grad2));
      -webkit-background-clip: text;
      background-clip: text;
      color: transparent;
    }
    .glass {
      background: rgba(255,255,255,0.06);
      border: 1px solid rgba(255,255,255,0.08);
      box-shadow: 0 10px 30px rgba(0,0,0,.3);
      backdrop-filter: blur(8px);
      border-radius: 20px;
    }
    .btn-gradient {
      background-image: linear-gradient(90deg, var(--grad1), var(--grad2));
      border: none;
      color: white;
    }
    .btn-gradient:hover {
      filter: brightness(1.1);
    }
    .gantt-bar {
      border-radius: 10px;
      padding: .25rem .5rem;
      font-weight: 600;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .gantt-track {
      position: relative;
      width: 100%;
      height: 44px;
      border-radius: 12px;
      padding: 6px;
      background: rgba(255,255,255,0.04);
      border: 1px dashed rgba(255,255,255,0.08);
    }
    .gantt-seg {
      position: absolute;
      top: 6px;
      bottom: 6px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: .9rem;
      border: 1px solid rgba(255,255,255,0.15);
    }
    .badge-soft {
      background: rgba(37,99,235,.15); border: 1px solid rgba(37,99,235,.35); color: #cbd5ff;
    }
    .table thead th { color: #c7d2fe; }
    .table-hover>tbody>tr:hover>td { background: rgba(255,255,255,0.04); }
    .form-control, .form-select {
      background: rgba(255,255,255,0.06); color: #e2e8f0; border: 1px solid rgba(255,255,255,0.1);
    }
    .form-control:focus, .form-select:focus {
      background: rgba(255,255,255,0.09); color: #fff; border-color: var(--grad2); box-shadow: 0 0 0 .25rem rgba(99,102,241,.2);
    }
    footer { color: #94a3b8; }
  </style>
</head>
<body>
  <div class="container py-4 py-lg-5">
    <header class="mb-4 text-center">
      <h1 class="display-5 fw-bold brand-title">Algoritmos de Planificación de CPU</h1>
      <p class="lead text-secondary">FIFO/FCFS · SJF (SPN) · SRT · Round Robin · Realimentación (MLFQ)</p>
    </header>

    <div class="row g-4">
      <div class="col-lg-5">
        <div class="p-4 glass">
          <h5 class="mb-3"><i class="bi bi-sliders"></i> Configuración</h5>
          <form method="post" id="formPlanif">
            <div class="mb-3">
              <label class="form-label">Algoritmo</label>
              <select class="form-select" name="algoritmo" id="algoritmo" onchange="toggleParams()">
                <?php
                $options = ['FCFS'=>'FCFS / FIFO','FIFO'=>'FIFO (alias FCFS)','SJF'=>'SJF (No expulsivo / SPN)','SPN'=>'SPN (alias SJF)','SRT'=>'SRT (Shortest Remaining Time)','RR'=>'Round Robin','MLFQ'=>'Realimentación (MLFQ)'];
                foreach ($options as $val=>$label) {
                    $sel = ($selAlgo === $val) ? 'selected' : '';
                    echo "<option value=\"$val\" $sel>$label</option>";
                }
                ?>
              </select>
            </div>

            <div id="paramsRR" class="mb-3" style="display:none">
              <label class="form-label">Quantum (RR)</label>
              <input type="number" min="1" class="form-control" name="quantum" value="<?= sanitize($quantum) ?>">
            </div>

            <div id="paramsMLFQ" class="row g-3" style="display:none">
              <div class="col-6">
                <label class="form-label">Quantum Q1</label>
                <input type="number" min="1" class="form-control" name="q1" value="<?= sanitize($_POST['q1'] ?? 2) ?>">
              </div>
              <div class="col-6">
                <label class="form-label">Quantum Q2</label>
                <input type="number" min="1" class="form-control" name="q2" value="<?= sanitize($_POST['q2'] ?? 4) ?>">
              </div>
            </div>

            <hr class="my-4">

            <div class="d-flex align-items-center justify-content-between mb-2">
              <h5 class="mb-0"><i class="bi bi-diagram-3"></i> Procesos</h5>
              <div>
                <button type="button" class="btn btn-sm btn-outline-light me-2" onclick="addRow()"><i class="bi bi-plus-circle"></i> Agregar</button>
                <button type="button" class="btn btn-sm btn-outline-warning" onclick="loadDemo()"><i class="bi bi-stars"></i> Demo</button>
              </div>
            </div>

            <div class="table-responsive">
              <table class="table table-sm table-hover align-middle">
                <thead>
                  <tr>
                    <th>Nombre</th>
                    <th>Llegada</th>
                    <th>Ráfaga</th>
                    <th class="text-center">Acción</th>
                  </tr>
                </thead>
                <tbody id="tbody">
                  <?php
                  $rows = max(count($names), 5);
                  for ($i=0; $i<$rows; $i++):
                    $nm = sanitize($names[$i] ?? ("P".($i+1)));
                    $at = sanitize($arrivals[$i] ?? ($default_arrival[$i] ?? 0));
                    $bt = sanitize($bursts[$i]   ?? ($default_burst[$i]   ?? 1));
                  ?>
                  <tr>
                    <td><input name="name[]" class="form-control form-control-sm" value="<?= $nm ?>"></td>
                    <td><input name="arrival[]" type="number" min="0" class="form-control form-control-sm" value="<?= $at ?>"></td>
                    <td><input name="burst[]" type="number" min="1" class="form-control form-control-sm" value="<?= $bt ?>"></td>
                    <td class="text-center">
                      <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeRow(this)"><i class="bi bi-trash"></i></button>
                    </td>
                  </tr>
                  <?php endfor; ?>
                </tbody>
              </table>
            </div>

            <div class="d-grid">
              <button class="btn btn-gradient btn-lg mt-2"><i class="bi bi-cpu"></i> Ejecutar</button>
            </div>
          </form>
        </div>
      </div>

      <div class="col-lg-7">
        <div class="p-4 glass mb-4">
          <div class="d-flex align-items-center justify-content-between">
            <h5 class="mb-0"><i class="bi bi-graph-up"></i> Diagrama de Gantt</h5>
            <span class="badge rounded-pill badge-soft"><?= sanitize($selAlgo) ?></span>
          </div>
          <hr>
          <?php if ($gantt && count($gantt)>0): 
              // calcular ancho proporcional
              $minStart = min(array_map(fn($s)=>$s['start'],$gantt));
              $maxEnd   = max(array_map(fn($s)=>$s['end'],$gantt));
              $totalLen = max(1, $maxEnd - $minStart);
          ?>
            <div class="gantt-track mb-3 position-relative">
              <?php foreach ($gantt as $idx=>$seg):
                $left = ($seg['start'] - $minStart) / $totalLen * 100;
                $width = max(1, ($seg['end'] - $seg['start']) / $totalLen * 100);
              ?>
                <div class="gantt-seg gantt-bar"
                     style="left: <?= $left ?>%; width: <?= $width ?>%;
                            background: linear-gradient(90deg, rgba(14,165,233,.4), rgba(99,102,241,.5));">
                  <?= sanitize($seg['name']) ?> (<?= (int)$seg['start'] ?>–<?= (int)$seg['end'] ?>)
                </div>
              <?php endforeach; ?>
            </div>
            <div class="small text-secondary">
              Tiempo total: <span class="badge bg-secondary-subtle text-light border"><?= (int)$totalLen ?></span>
              &nbsp;|&nbsp; Inicio: <?= (int)$minStart ?> &middot; Fin: <?= (int)$maxEnd ?>
            </div>
          <?php else: ?>
            <div class="text-secondary">Ejecuta un algoritmo para visualizar el Gantt.</div>
          <?php endif; ?>
        </div>

        <div class="p-4 glass">
          <h5 class="mb-3"><i class="bi bi-table"></i> Resultados</h5>
          <?php if ($result): ?>
          <div class="table-responsive">
            <table class="table table-hover align-middle">
              <thead>
                <tr>
                  <th>Proceso</th>
                  <th>Llegada</th>
                  <th>Ráfaga</th>
                  <th>Inicio</th>
                  <th>Fin</th>
                  <th>Espera (WT)</th>
                  <th>Retorno (TAT)</th>
                  <th>Respuesta (RT)</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($result as $name=>$r): ?>
                <tr>
                  <td><span class="badge rounded-pill badge-soft"><?= sanitize($name) ?></span></td>
                  <td><?= (int)$r['arrival'] ?></td>
                  <td><?= (int)$r['burst'] ?></td>
                  <td><?= $r['start'] !== null ? (int)$r['start'] : '-' ?></td>
                  <td><?= $r['finish'] !== null ? (int)$r['finish'] : '-' ?></td>
                  <td><?= isset($r['waiting']) ? (int)$r['waiting'] : '-' ?></td>
                  <td><?= isset($r['turnaround']) ? (int)$r['turnaround'] : '-' ?></td>
                  <td><?= isset($r['response']) ? (int)$r['response'] : '-' ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot>
                <tr class="table-dark">
                  <th colspan="5" class="text-end">Promedios</th>
                  <th><?= number_format($avg['avg_waiting'] ?? 0, 2) ?></th>
                  <th><?= number_format($avg['avg_turnaround'] ?? 0, 2) ?></th>
                  <th><?= number_format($avg['avg_response'] ?? 0, 2) ?></th>
                </tr>
              </tfoot>
            </table>
          </div>
          <?php else: ?>
            <div class="text-secondary">Agrega procesos y ejecuta para ver la tabla de métricas.</div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <footer class="pt-4 text-center small">
      <hr class="border-secondary">
      <div>
        Hecho con <i class="bi bi-heart-fill text-danger"></i> usando PHP + Bootstrap 5
      </div>
    </footer>
  </div>

  <script>
    const algoSelect = document.getElementById('algoritmo');
    function toggleParams() {
      const v = algoSelect.value;
      document.getElementById('paramsRR').style.display = (v === 'RR') ? 'block' : 'none';
      document.getElementById('paramsMLFQ').style.display = (v === 'MLFQ') ? 'flex' : 'none';
    }
    toggleParams();

    function addRow() {
      const tr = document.createElement('tr');
      tr.innerHTML = `
        <td><input name="name[]" class="form-control form-control-sm" value=""></td>
        <td><input name="arrival[]" type="number" min="0" class="form-control form-control-sm" value="0"></td>
        <td><input name="burst[]" type="number" min="1" class="form-control form-control-sm" value="1"></td>
        <td class="text-center">
          <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeRow(this)"><i class="bi bi-trash"></i></button>
        </td>
      `;
      document.getElementById('tbody').appendChild(tr);
    }
    function removeRow(btn) {
      const tr = btn.closest('tr');
      tr.parentNode.removeChild(tr);
    }
    function loadDemo() {
      const demo = [
        {n:'P1',a:0,b:5},
        {n:'P2',a:1,b:3},
        {n:'P3',a:2,b:8},
        {n:'P4',a:3,b:6},
        {n:'P5',a:4,b:2},
      ];
      const tbody = document.getElementById('tbody');
      tbody.innerHTML = '';
      demo.forEach(d=>{
        const tr = document.createElement('tr');
        tr.innerHTML = `
          <td><input name="name[]" class="form-control form-control-sm" value="${d.n}"></td>
          <td><input name="arrival[]" type="number" min="0" class="form-control form-control-sm" value="${d.a}"></td>
          <td><input name="burst[]" type="number" min="1" class="form-control form-control-sm" value="${d.b}"></td>
          <td class="text-center">
            <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeRow(this)"><i class="bi bi-trash"></i></button>
          </td>
        `;
        tbody.appendChild(tr);
      });
    }
  </script>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
