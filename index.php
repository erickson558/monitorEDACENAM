<?php
/**
 * Monitor EDA CENAM — versión con:
 * 1) Botón "Ver estado de 3PPMon" visible en todas las cards
 * 2) Filtro de búsqueda en modales (SM instalados y SM disponibles)
 * - Auto refresh 60s (ON por defecto)
 * - Descarga robusta con sufijos de región (p. ej. _CR, -CR, .CR)
 * - UP/DOWN resaltado en 3PP
 * PHP 5.4.31 (EasyPHP 14.x)
 */
ini_set('display_errors', 0);
error_reporting(E_ALL);

/* ================== CONFIG ================== */
function sys_sep($p){ return str_replace(array('/', '\\'), DIRECTORY_SEPARATOR, $p); }

$BASE_PATH_DIR = sys_sep(__DIR__ . DIRECTORY_SEPARATOR . 'uploads');
$BASE_REAL     = realpath($BASE_PATH_DIR);
$BASE_FOR_GUARD= $BASE_REAL ? $BASE_REAL : $BASE_PATH_DIR;

/* Carpetas EDA físicas */
$EDA_DIRS  = array('SMGT','SMSV','SMHN','SMNI','SMCR','STBYGTHN','SMSTBYSVNICR');

/* Mapeo etiqueta visible */
function eda_label($eda) {
  switch($eda){
    case 'SMGT': return 'EDA GT';
    case 'SMSV': return 'EDA SV';
    case 'SMHN': return 'EDA HN';
    case 'SMNI': return 'EDA NI';
    case 'SMCR': return 'EDA CR';
    case 'STBYGTHN': return 'EDA STBY GT / HN';
    case 'SMSTBYSVNICR': return 'EDA STBY SV / NI / CR';
    default: return $eda;
  }
}

/* Sufijos regionales por EDA (para generar claves alternativas) */
$EDA_REGIONS = array(
  'SMGT' => array('GT'),
  'SMSV' => array('SV'),
  'SMHN' => array('HN'),
  'SMNI' => array('NI'),
  'SMCR' => array('CR'),
  'STBYGTHN' => array('GT','HN'),
  'SMSTBYSVNICR' => array('SV','NI','CR'),
);

$CACHE_DIR = sys_sep($BASE_PATH_DIR . DIRECTORY_SEPARATOR . 'cache');
if (!is_dir($CACHE_DIR)) { @mkdir($CACHE_DIR, 0777, true); }
$CACHE_SUMMARY_FILE = sys_sep($CACHE_DIR . DIRECTORY_SEPARATOR . 'summary.json');

$CSV_PREVIEW_LIMIT = 2000;

$PATTERN_STATUS_EDA = '/^status_eda.*\.csv$/i';
$PATTERN_STATUS_3PP = '/^status3pp.*\.csv$/i';
$PATTERN_TAR_GZ     = '/\.tar\.gz$/i';

/* ================== HELPERS ================== */
function guardFileForDownload($base, $candidatePath){
  if (!$base || !$candidatePath) return false;
  $candidatePath = sys_sep($candidatePath);
  $baseNorm = str_replace('\\','/', $base);

  $p = realpath($candidatePath);
  if ($p === false && preg_match('/^[a-zA-Z]:\\\\/', $candidatePath)) {
    $long = '\\\\?\\' . $candidatePath;
    if (is_file($long)) $p = $candidatePath;
  }
  if ($p === false) {
    $candClean = preg_replace('/\.\.|[\/\\\\]+/', DIRECTORY_SEPARATOR, $candidatePath);
    $cmpCand = str_replace('\\','/', $candClean);
    if (strpos($cmpCand, $baseNorm) === 0 && is_file($candClean)) {
      $p = $candClean;
    }
  }
  if ($p === false) return false;
  $cmpP = str_replace('\\','/',$p);
  if (strpos($cmpP, $baseNorm) !== 0) return false;
  return $p;
}
function resolveCsvPath($basePath, $eda, $csv){
  $csv = trim($csv);
  $csv = str_replace(array('..','/','\\'), '', $csv);
  $cand1 = sys_sep($basePath . DIRECTORY_SEPARATOR . $eda . DIRECTORY_SEPARATOR . $csv);
  $cand2 = sys_sep($basePath . DIRECTORY_SEPARATOR . $csv);
  if (is_file($cand1)) return $cand1;
  if (is_file($cand2)) return $cand2;
  return $cand1;
}
function resolveTarPath($basePath, $eda, $tar){
  $tar = trim($tar);
  $tar = str_replace(array('..','/','\\'), '', $tar);
  $cand1 = sys_sep($basePath . DIRECTORY_SEPARATOR . $eda . DIRECTORY_SEPARATOR . $tar);
  $cand2 = sys_sep($basePath . DIRECTORY_SEPARATOR . $tar);
  if (is_file($cand1)) return $cand1;
  if (is_file($cand2)) return $cand2;
  return $cand1;
}
function extractVersionFromFilename($name){
  if (preg_match('/-v?(\d+(?:\.\d+)+)/i', $name, $m)) return $m[1];
  if (preg_match('/_(\d+(?:\.\d+)+)\.tar\.gz$/i', $name, $m)) return $m[1];
  if (preg_match('/[\-_\.](\d+(?:\.\d+)+)[\-_\.][A-Za-z]{2,3}\.tar\.gz$/', $name, $m)) return $m[1];
  return null;
}
function pickLatestFile($files, $byVersion){
  if (!$files) return null;
  if ($byVersion){
    $best=null; $bestVer=null; $bestMtime=-1;
    foreach($files as $f){
      $ver = extractVersionFromFilename(basename($f));
      $mtime = @filemtime($f);
      if ($ver !== null){
        if ($bestVer===null || version_compare($ver,$bestVer,'>') || ($ver===$bestVer && $mtime>$bestMtime)){
          $best=$f; $bestVer=$ver; $bestMtime=$mtime;
        }
      } else {
        if ($bestVer===null && $mtime>$bestMtime){ $best=$f; $bestMtime=$mtime; }
      }
    }
    return $best;
  }
  $best=null; $bestMtime=-1; foreach($files as $f){ $m=@filemtime($f); if($m>$bestMtime){ $best=$f; $bestMtime=$m; } }
  return $best;
}
function readCsvPreview($fullPath, $limitRows, &$debugNote){
  $debugNote = '';
  clearstatcache(true, $fullPath);
  if (!is_readable($fullPath)) return array('error'=>'CSV no es legible','file'=>$fullPath);

  $fh = @fopen($fullPath,'rb');
  if (!$fh && preg_match('/^[a-zA-Z]:\\\\/',$fullPath)){
    $long='\\\\?\\'.$fullPath; $fh=@fopen($long,'rb'); if($fh) $debugNote='Abierto con long-path.';
  }
  if(!$fh){
    $blob=@file_get_contents($fullPath);
    if($blob===false) return array('error'=>'No se pudo abrir CSV','file'=>$fullPath);
    $lines=preg_split('/\r\n|\r|\n/',$blob);
    if(!$lines||!count($lines)) return array('error'=>'CSV vacío','file'=>$fullPath);
    $headers=str_getcsv($lines[0]); $rows=array(); $cnt=0;
    for($i=1;$i<count($lines)&&$cnt<$limitRows;$i++){ if($lines[$i]==='') continue; $rows[]=str_getcsv($lines[$i]); $cnt++; }
    return array('headers'=>$headers,'rows'=>$rows,'limited'=>($cnt>=$limitRows),'src'=>$fullPath,'note'=>'Leído con file_get_contents.');
  }
  $headers=fgetcsv($fh,100000,','); if(!is_array($headers)){ fclose($fh); return array('error'=>'CSV vacío','file'=>$fullPath); }
  $rows=array(); $cnt=0; while(($r=fgetcsv($fh,100000,','))!==false){ $rows[]=$r; $cnt++; if($cnt>=$limitRows) break; } fclose($fh);
  return array('headers'=>$headers,'rows'=>$rows,'limited'=>($cnt>=$limitRows),'src'=>$fullPath,'note'=>$debugNote);
}
function csvCountByStatus($csvFile, $statusColName){
  $res=array('ok'=>0,'error'=>0,'warn'=>0,'info'=>0,'total'=>0);
  $fh=@fopen($csvFile,'rb'); if(!$fh) return $res;
  $headers=fgetcsv($fh,100000,','); if(!is_array($headers)){ fclose($fh); return $res; }
  $idx=-1; for($i=0;$i<count($headers);$i++){ if(strcasecmp($headers[$i],$statusColName)===0){ $idx=$i; break; } }
  while(($r=fgetcsv($fh,100000,','))!==false){
    $res['total']++;
    if($idx>=0 && isset($r[$idx])){
      $v=strtolower(trim($r[$idx]));
      if(strpos($v,'ok')!==false || $v==='up') $res['ok']++;
      elseif(strpos($v,'error')!==false || $v==='down' || $v==='nok') $res['error']++;
      elseif(strpos($v,'warn')!==false) $res['warn']++;
      elseif(strpos($v,'info')!==false) $res['info']++;
    }
  }
  fclose($fh); return $res;
}
function out_json($arr){
  if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
  echo json_encode($arr);
  exit;
}

/* ================== ROUTER ================== */
$action = isset($_GET['action']) ? $_GET['action'] : '';

if ($action === 'scan') {
  $items=array();
  foreach($EDA_DIRS as $eda){
    $dir = sys_sep($BASE_PATH_DIR . DIRECTORY_SEPARATOR . $eda);
    $exists=is_dir($dir);
    $statusEda=array(); $status3pp=array(); $tars=array();
    if($exists){
      foreach (@scandir($dir) ?: array() as $name) {
        if ($name === '.' || $name === '..') continue;
        $path = sys_sep($dir . DIRECTORY_SEPARATOR . $name);
        if (is_file($path)) {
          if(preg_match($PATTERN_STATUS_EDA,$name)) $statusEda[]=$path;
          if(preg_match($PATTERN_STATUS_3PP,$name)) $status3pp[]=$path;
          if(preg_match($PATTERN_TAR_GZ,$name))     $tars[]=$path;
        }
      }
    }
    $latestSM  = pickLatestFile($statusEda,false);
    $latest3PP = pickLatestFile($status3pp,false);
    $latestTar = pickLatestFile($tars,true);
    $ver = $latestTar ? (extractVersionFromFilename(basename($latestTar)) ?: '—') : '—';
    $stats=array('ok'=>0,'error'=>0,'warn'=>0,'info'=>0,'total'=>0);
    if($latestSM) $stats=csvCountByStatus($latestSM,'Status');
    $items[] = array(
      'eda'=>$eda,'exists'=>$exists?1:0,
      'latest_sm'=>$latestSM?basename($latestSM):'',
      'latest_3pp'=>$latest3PP?basename($latest3PP):'',
      'latest_tar'=>$latestTar?basename($latestTar):'','ver'=>$ver,
      'ok'=>$stats['ok'],'error'=>$stats['error'],'warn'=>$stats['warn'],'info'=>$stats['info'],'total'=>$stats['total'],
      'mtime_sm'=>$latestSM?@filemtime($latestSM):0,'mtime_3pp'=>$latest3PP?@filemtime($latest3PP):0,'mtime_tar'=>$latestTar?@filemtime($latestTar):0
    );
  }
  @file_put_contents($CACHE_SUMMARY_FILE, json_encode(array('ts'=>time(),'items'=>$items)));
  out_json(array('items'=>$items,'when'=>date('Y-m-d H:i:s')));
}

/* Listado de SM disponibles por EDA (modulo|version) — genera claves alternativas */
if ($action === 'list_sm') {
  $eda = isset($_GET['eda']) ? $_GET['eda'] : '';
  global $EDA_DIRS, $EDA_REGIONS;
  if (!in_array($eda, $EDA_DIRS)) out_json(array('error'=>'EDA inválido'));
  $dir = sys_sep($BASE_PATH_DIR . DIRECTORY_SEPARATOR . $eda);
  if (!is_dir($dir)) out_json(array('eda'=>$eda, 'pairs'=>new stdClass()));

  $regions = isset($EDA_REGIONS[$eda]) ? $EDA_REGIONS[$eda] : array();
  $pairs = array(); // key => filename
  foreach (@scandir($dir) ?: array() as $name) {
    if ($name === '.' || $name === '..') continue;
    if (!preg_match('/\.tar\.gz$/i', $name)) continue;

    if (preg_match('/^(.+?)[\-_]v?(\d+(?:\.\d+)*)(?:[._-]([A-Za-z]{2,3}))?\.tar\.gz$/i', $name, $m)) {
      $mod = strtolower(preg_replace('/\s+/', '', trim($m[1])));
      $ver = strtolower(trim($m[2]));
      $reg = isset($m[3]) ? strtolower($m[3]) : '';

      $pairs[$mod.'|'.$ver] = $name;

      if ($reg !== '') {
        $pairs[$mod.'|'.$ver.'_'.$reg] = $name;
        $pairs[$mod.'|'.$ver.'-'.$reg] = $name;
        $pairs[$mod.'|'.$ver.'.'.$reg] = $name;
      } else {
        foreach ($regions as $r) {
          $r = strtolower($r);
          $pairs[$mod.'|'.$ver.'_'.$r] = $name;
          $pairs[$mod.'|'.$ver.'-'.$r] = $name;
          $pairs[$mod.'|'.$ver.'.'.$r] = $name;
        }
      }
    }
  }
  out_json(array('eda'=>$eda, 'pairs'=>$pairs));
}

/* Listar TODOS los .tar.gz de un EDA (para modal "SM disponibles") */
if ($action === 'list_all_tars') {
  $eda = isset($_GET['eda']) ? $_GET['eda'] : '';
  if (!in_array($eda, $EDA_DIRS)) out_json(array('error'=>'EDA inválido'));
  $dir = sys_sep($BASE_PATH_DIR . DIRECTORY_SEPARATOR . $eda);
  if (!is_dir($dir)) out_json(array('eda'=>$eda, 'files'=>array()));

  $files = array();
  foreach (@scandir($dir) ?: array() as $name) {
    if ($name === '.' || $name === '..') continue;
    if (!preg_match('/\.tar\.gz$/i', $name)) continue;
    $path = sys_sep($dir . DIRECTORY_SEPARATOR . $name);
    if (!is_file($path)) continue;
    $mtime = @filemtime($path);
    $size  = @filesize($path);
    $mod = ''; $ver = ''; $reg = '';
    if (preg_match('/^(.+?)[\-_]v?(\d+(?:\.\d+)*)(?:[._-]([A-Za-z]{2,3}))?\.tar\.gz$/i', $name, $m)) {
      $mod = trim($m[1]); $ver = trim($m[2]); $reg = isset($m[3])?$m[3]:'';
    }
    $files[] = array(
      'file'=>$name, 'mtime'=>$mtime ? $mtime : 0, 'size'=>$size ? $size : 0,
      'module'=>$mod, 'version'=>$ver . ($reg?(' '.$reg):'')
    );
  }
  usort($files, function($a,$b){ return ($b['mtime'] - $a['mtime']); });
  out_json(array('eda'=>$eda,'files'=>$files));
}

/* CSV a JSON (preview) */
if ($action === 'csvjson') {
  if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
  $eda = isset($_GET['eda']) ? $_GET['eda'] : '';
  $csv = isset($_GET['csv']) ? $_GET['csv'] : '';
  if (!in_array($eda,$EDA_DIRS)) { echo json_encode(array('error'=>'EDA inválido')); exit; }
  if (!$csv) { echo json_encode(array('error'=>'Parámetro csv faltante')); exit; }
  $csvPath = resolveCsvPath($BASE_PATH_DIR,$eda,$csv);
  $safe    = guardFileForDownload($BASE_FOR_GUARD,$csvPath);
  if (!$safe || !is_file($safe)) { echo json_encode(array('error'=>'CSV no encontrado','debug'=>array('eda'=>$eda,'csv'=>$csv))); exit; }
  $note=''; $out=readCsvPreview($safe,$CSV_PREVIEW_LIMIT,$note);
  if (isset($out['error'])) { $out['eda']=$eda; $out['csv_param']=$csv; echo json_encode($out); exit; }
  if ($note) $out['note']=$note;
  echo json_encode($out); exit;
}

/* Exportar vista actual del CSV */
if ($action === 'download_view_csv') {
  $raw=@file_get_contents('php://input'); $j=@json_decode($raw,true);
  if (!is_array($j) || !isset($j['headers'])) out_json(array('error'=>'Payload inválido'));
  $fname='vista_'.date('Ymd_His').'.csv';
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="'.$fname.'"');
  $out=fopen('php://output','w'); fputcsv($out,$j['headers']); if(!empty($j['rows'])) foreach($j['rows'] as $r) fputcsv($out,$r); fclose($out); exit;
}

/* Descargar CSV original */
if ($action === 'download_csv') {
  $eda=isset($_GET['eda'])?$_GET['eda']:''; $csv=isset($_GET['csv'])?$_GET['csv']:'';
  if (!in_array($eda,$EDA_DIRS)) { header('HTTP/1.1 400'); echo 'EDA inválido'; exit; }
  if (!$csv) { header('HTTP/1.1 400'); echo 'Falta archivo CSV'; exit; }
  if (!preg_match('/\.csv(\.gz)?$/i',$csv)) { header('HTTP/1.1 400'); echo 'Extensión no permitida'; exit; }
  $csvPath=resolveCsvPath($BASE_PATH_DIR,$eda,$csv); $safe=guardFileForDownload($BASE_FOR_GUARD,$csvPath);
  if (!$safe || !is_file($safe)) { header('HTTP/1.1 404'); echo 'CSV no encontrado'; exit; }
  $fname=basename($safe); header(preg_match('/\.gz$/i',$fname)?'Content-Type: application/gzip':'Content-Type: text/csv; charset=utf-8');
  header('Content-Description: File Transfer'); header('Content-Disposition: attachment; filename="'.$fname.'"'); header('Content-Transfer-Encoding: binary'); header('Content-Length: '.filesize($safe));
  if (ob_get_level()) @ob_end_clean();
  $fh=@fopen($safe,'rb'); if(!$fh){ header('HTTP/1.1 500'); echo 'No se pudo abrir CSV'; exit; }
  while(!feof($fh)){ echo fread($fh,8192); flush(); } fclose($fh); exit;
}

/* Descargar TAR por nombre de archivo (SM disponibles) */
if ($action === 'download_tar') {
  $eda=isset($_GET['eda'])?$_GET['eda']:''; $tar=isset($_GET['tar'])?$_GET['tar']:'';
  if (!in_array($eda,$EDA_DIRS)) { header('HTTP/1.1 400'); echo 'EDA inválido'; exit; }
  if (!$tar || !preg_match('/\.tar\.gz$/i',$tar)) { header('HTTP/1.1 400'); echo 'Extensión no permitida'; exit; }
  $tarPath=resolveTarPath($BASE_PATH_DIR,$eda,$tar); $safe=guardFileForDownload($BASE_FOR_GUARD,$tarPath);
  if (!$safe || !is_file($safe)) { header('HTTP/1.1 404'); echo 'TAR no encontrado'; exit; }
  $fname=basename($safe);
  header('Content-Description: File Transfer');
  header('Content-Type: application/gzip');
  header('Content-Disposition: attachment; filename="'.$fname.'"');
  header('Content-Transfer-Encoding: binary');
  header('Content-Length: ' . filesize($safe));
  if (ob_get_level()) @ob_end_clean();
  $fh=@fopen($safe,'rb'); if(!$fh){ header('HTTP/1.1 500'); echo 'No se pudo abrir TAR'; exit; }
  while(!feof($fh)){ echo fread($fh,8192); flush(); } fclose($fh); exit;
}

/* Descargar SM (módulo + versión) con soporte de sufijos región */
if ($action === 'download_sm') {
  $eda    = isset($_GET['eda']) ? $_GET['eda'] : '';
  $module = isset($_GET['module']) ? $_GET['module'] : '';
  $version= isset($_GET['version']) ? $_GET['version'] : '';
  if (!in_array($eda,$EDA_DIRS)) { header('HTTP/1.1 400'); echo 'EDA inválido'; exit; }
  if (!$module || !$version)    { header('HTTP/1.1 400'); echo 'Faltan parámetros'; exit; }

  $mod = preg_replace('/[^A-Za-z0-9._-]+/','', $module);
  $verRaw = preg_replace('/[^0-9A-Za-z._-]/','', $version);
  $verNum = $verRaw; $verReg = '';
  if (preg_match('/^(\d+(?:\.\d+)*)(?:[._-]([A-Za-z]{2,3}))?$/', $verRaw, $m)) {
    $verNum = $m[1];
    $verReg = isset($m[2]) ? $m[2] : '';
  }

  $dir = sys_sep($BASE_PATH_DIR . DIRECTORY_SEPARATOR . $eda);
  if (!is_dir($dir)) { header('HTTP/1.1 404'); echo 'Directorio EDA no existe'; exit; }

  $regsToTry = array();
  if ($verReg !== '') $regsToTry[] = $verReg;
  global $EDA_REGIONS;
  if (isset($EDA_REGIONS[$eda])) $regsToTry = array_unique(array_merge($regsToTry, $EDA_REGIONS[$eda]));

  $seps = array('-', '_');
  $regSeps = array('-', '_', '.');

  $cands = array();
  foreach ($seps as $s) { $cands[] = $mod.$s.$verNum.'.tar.gz'; }
  foreach ($regsToTry as $r){
    foreach ($seps as $s){
      foreach ($regSeps as $rs){
        $cands[] = $mod.$s.$verNum.$rs.strtoupper($r).'.tar.gz';
        $cands[] = $mod.$s.$verNum.$rs.strtolower($r).'.tar.gz';
      }
    }
  }
  $modAlt = str_replace('_','-',$mod);
  if ($modAlt !== $mod){
    foreach ($seps as $s) { $cands[] = $modAlt.$s.$verNum.'.tar.gz'; }
    foreach ($regsToTry as $r){
      foreach ($seps as $s){
        foreach ($regSeps as $rs){
          $cands[] = $modAlt.$s.$verNum.$rs.strtoupper($r).'.tar.gz';
          $cands[] = $modAlt.$s.$verNum.$rs.strtolower($r).'.tar.gz';
        }
      }
    }
  }

  $found = null;
  foreach($cands as $cand){
    $p = sys_sep($dir . DIRECTORY_SEPARATOR . $cand);
    if (is_file($p)) { $found = $p; break; }
  }
  if (!$found){
    $lowMod=strtolower($mod); $lowVer=strtolower($verNum);
    $needReg = ($verReg!=='');
    $lowReg = strtolower($verReg);
    foreach (@scandir($dir) ?: array() as $name) {
      if ($name === '.' || $name === '..') continue;
      if (!preg_match('/\.tar\.gz$/i',$name)) continue;
      $ln=strtolower($name);
      if (strpos($ln,$lowMod)!==false && strpos($ln,$lowVer)!==false){
        if (!$needReg || strpos($ln, $lowReg)!==false){
          $found=sys_sep($dir.DIRECTORY_SEPARATOR.$name); break;
        }
      }
    }
  }
  if (!$found) { header('HTTP/1.1 404'); echo 'SM no encontrado'; exit; }
  $safe=guardFileForDownload($BASE_FOR_GUARD,$found);
  if(!$safe || !is_file($safe)) { header('HTTP/1.1 404'); echo 'Archivo no disponible'; exit; }
  $fname=basename($safe);
  header('Content-Description: File Transfer');
  header('Content-Type: application/gzip');
  header('Content-Disposition: attachment; filename="'.$fname.'"');
  header('Content-Transfer-Encoding: binary');
  header('Content-Length: ' . filesize($safe));
  if (ob_get_level()) @ob_end_clean();
  $fh=@fopen($safe,'rb'); if(!$fh){ header('HTTP/1.1 500'); echo 'No se pudo abrir TAR'; exit; }
  while(!feof($fh)){ echo fread($fh,8192); flush(); } fclose($fh); exit;
}

/* ================== HTML ================== */
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Monitor EDA CENAM</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"/>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css"/>
<link rel="stylesheet" href="https://unpkg.com/aos@2.3.4/dist/aos.css"/>
<style>
  :root{
    --bg:#0b1226; --txt:#f4f7ff; --muted:#dbe7ff;
    --accent:#5b8cff; --accent-2:#7c5bff;
    --ok:#10b981; --err:#ef4444; --warn:#f59e0b; --info:#3b82f6;
    --panel:rgba(255,255,255,.12); --panel-bd:rgba(255,255,255,.22);
    --card-bg:linear-gradient(180deg, rgba(91,140,255,.12), rgba(124,91,255,.10));
    --card-bd:rgba(125,155,255,.40);
    --chip-bd:rgba(255,255,255,.30);
    --chip-ok:rgba(16,185,129,.20); --chip-err:rgba(239,68,68,.22);
    --chip-warn:rgba(245,158,11,.22); --chip-info:rgba(59,130,246,.22);
    --table-head:#1f2b4d; --table-row:#142043; --table-bd:#3c4f86;
  }
  body{
    background:
      radial-gradient(1200px 600px at 10% -10%, rgba(124,91,255,.24), transparent 60%),
      radial-gradient(1000px 500px at 110% 10%, rgba(91,140,255,.18), transparent 60%),
      var(--bg);
    color:var(--txt);
    overflow-x:hidden;
  }
  .grad-line{ height:3px;background:linear-gradient(90deg,var(--accent),var(--accent-2)); filter:blur(.2px); border-radius:3px; animation: slideGrad 8s linear infinite; }
  @keyframes slideGrad{ 0%{transform:translateX(-50%);} 100%{transform:translateX(50%);} }
  .brand-title{ font-weight:800; letter-spacing:.5px; color:#fff; text-shadow:0 6px 20px rgba(0,0,0,.3); }
  .glass{ background:var(--panel); border:1px solid var(--panel-bd); border-radius:16px; backdrop-filter: blur(6px); }

  .btn-soft{ background:rgba(255,255,255,.16); border:1px solid rgba(255,255,255,.36); color:#fff; position:relative; overflow:hidden; }
  .btn-soft:hover{ background:rgba(255,255,255,.24); color:#fff; box-shadow:0 8px 24px rgba(124,91,255,.25); }
  .btn-primary{ background:linear-gradient(90deg, var(--accent), var(--accent-2)); border:0; box-shadow:0 10px 26px rgba(91,140,255,.35); }
  .btn-primary:hover{ filter:brightness(1.08); transform: translateY(-1px); }
  .btn:active::after{
    content:""; position:absolute; left:50%; top:50%; width:5px; height:5px; border-radius:999px;
    transform:translate(-50%,-50%); background:rgba(255,255,255,.6); animation:ripple .6s ease-out forwards;
  }
  @keyframes ripple{ to{opacity:0; width:260px; height:260px;} }

  .overall{ padding:.2rem .65rem; border-radius:999px; border:1px solid rgba(255,255,255,.35); font-weight:800; box-shadow: inset 0 0 0 1px rgba(255,255,255,.08); }
  .overall.ok{ background:rgba(16,185,129,.20); color:var(--ok); animation:pulseOk 2.4s ease-in-out infinite; }
  .overall.deg{ background:rgba(245,158,11,.20); color:var(--warn);}
  .overall.crit{ background:rgba(239,68,68,.22); color:var(--err); animation: pulseErr 1.2s ease-in-out infinite; }
  .overall.na{ background:rgba(255,255,255,.16); color:#f1f5f9;}

  .eda-card .card{
    background:var(--card-bg);
    border:1px solid var(--card-bd);
    border-radius:16px;
    box-shadow:0 12px 28px rgba(2,6,23,.45), inset 0 0 0 1px rgba(255,255,255,.06);
    transition: transform .25s ease, box-shadow .25s ease, border-color .25s ease;
  }
  .eda-card .card:hover{
    transform: translateY(-4px);
    border-color: rgba(153,178,255,.75);
    box-shadow:0 20px 40px rgba(2,6,23,.55), 0 0 0 2px rgba(153,178,255,.12) inset;
  }
  .eda-card h5{ color:#fff; font-weight:900; letter-spacing:.4px; }

  .stat-chip{
    display:inline-flex; align-items:center; gap:.45rem;
    padding:.5rem .8rem; border-radius:999px; font-weight:800;
    border:1px solid var(--chip-bd); color:#fff; position:relative; overflow:hidden;
  }
  .chip-ok{ background:var(--chip-ok); }
  .chip-err{ background:var(--chip-err); }
  .chip-warn{ background:var(--chip-warn); }
  .chip-info{ background:var(--chip-info); }
  .stat-chip::before{
    content:""; position:absolute; left:-40%; top:0; width:40%; height:100%; background:rgba(255,255,255,.18);
    transform:skewX(-25deg); filter:blur(2px); animation: shimmer 5s linear infinite;
  }

  .mini{ font-size:.98rem; color:#eef3ff; }
  .mini strong{ color:#ffffff; font-weight:900; }
  .mini .text-secondary{ color:#e0e9ff!important; }

  .modal-content{ border:1px solid var(--panel-bd); backdrop-filter: blur(6px); }
  .modal-header{ background:linear-gradient(90deg, var(--accent-2), var(--accent)); }
  .modal-header .modal-title{ color:#fff; text-shadow:0 2px 10px rgba(0,0,0,.25); }

  #csvTable, #smTable{ border-color:var(--table-bd); }
  #csvTable thead th, #smTable thead th{
    background:var(--table-head); color:#e6eefc; border-bottom:1px solid var(--table-bd);
    position:sticky; top:0; z-index:1;
  }
  #csvTable tbody td, #smTable tbody td{ background:var(--table-row); border-top:1px solid rgba(255,255,255,.12); transition: background .15s; }
  #csvTable tbody tr:nth-child(odd) td, #smTable tbody tr:nth-child(odd) td{ background:#101a39; }
  #csvTable tbody tr:hover td, #smTable tbody tr:hover td{ background:#1a2d60; }

  .up-tag{ color:var(--ok); font-weight:900; letter-spacing:.3px; }
  .down-tag{ color:var(--err); font-weight:900; letter-spacing:.3px; }

  .btn-row{ padding:.2rem .55rem; font-size:.85rem; }

  .ux-bar{
    background:rgba(255,255,255,.10); border:1px solid rgba(255,255,255,.22);
    border-radius:14px; padding:.75rem 1rem; backdrop-filter: blur(6px);
  }
  .switch{ display:inline-flex; align-items:center; gap:.55rem; user-select:none; cursor:pointer; }
  .switch input{ display:none; }
  .switch .track{ width:44px; height:24px; border-radius:999px; background:#334155; position:relative; transition:.2s; }
  .switch .dot{ position:absolute; width:18px; height:18px; border-radius:50%; background:#fff; top:3px; left:3px; transition:.2s; box-shadow:0 4px 10px rgba(0,0,0,.35); }
  .switch input:checked + .track{ background:linear-gradient(90deg,var(--accent),var(--accent-2)); }
  .switch input:checked + .track .dot{ left:23px; }

  /* Buscadores en modales */
  .modal-search{ display:flex; gap:.5rem; align-items:center; margin-bottom:.75rem; }
  .modal-search input{ background:rgba(255,255,255,.1); border:1px solid rgba(255,255,255,.25); color:#fff; }
/* Inputs de búsqueda en modals: fondo oscuro + texto/placeholder claros */
#csvModal .form-control,
#smModal  .form-control {
  background-color: #0f1a38 !important;   /* fondo oscuro */
  color: #ffffff !important;              /* texto blanco */
  border-color: rgba(255,255,255,.35) !important;
}

#csvModal .form-control::placeholder,
#smModal  .form-control::placeholder {
  color: #e6eeff !important;              /* hint blanco-azulado */
  opacity: 0.85;                          /* que se vea bien */
}

/* Compatibilidad extra (viejo Edge/IE) */
#csvModal .form-control::-ms-input-placeholder,
#smModal  .form-control::-ms-input-placeholder { color: #e6eeff !important; }
#csvModal .form-control:-ms-input-placeholder,
#smModal  .form-control:-ms-input-placeholder  { color: #e6eeff !important; }

/* Estado focus agradable */
#csvModal .form-control:focus,
#smModal  .form-control:focus {
  box-shadow: 0 0 0 .2rem rgba(124,91,255,.25) !important;
  border-color: #8da2ff !important;
}

</style>
</head>
<body>
<div class="grad-line"></div>

<div class="container py-4">
  <div class="d-flex align-items-center justify-content-between mb-3">
    <h1 class="brand-title m-0">Monitor EDA CENAM</h1>
    <div class="d-flex gap-2">
      <button id="btnRefresh" class="btn btn-soft"><i class="bi bi-arrow-repeat"></i> Actualizar</button>
      <button id="btnScan" class="btn btn-primary"><i class="bi bi-search"></i> Escanear</button>
    </div>
  </div>

  <!-- Barra UX -->
  <div id="uxApp" class="ux-bar mb-4">
    <div class="row g-2 align-items-center">
      <div class="col-md-6">
        <div class="input-group">
          <span class="input-group-text bg-transparent text-light border-light"><i class="bi bi-search"></i></span>
          <input v-model="query" id="fallbackSearch" type="text" class="form-control bg-transparent text-light border-light" placeholder="Filtrar por EDA o etiqueta visible (p. ej. GT, CR, STBY)…">
        </div>
      </div>
      <div class="col-md-3">
        <label class="switch">
          <input v-model="auto" id="fallbackAuto" type="checkbox" checked>
          <span class="track"><span class="dot"></span></span>
          <span class="text-light">Auto (1&nbsp;min)</span>
        </label>
        <div class="small text-muted mt-1">
          <span id="nextTick">Próxima actualización en: —</span>
        </div>
      </div>
      <div class="col-md-3">
        <label class="switch">
          <input v-model="anim" id="fallbackAnim" type="checkbox" checked>
          <span class="track"><span class="dot"></span></span>
          <span class="text-light">Animaciones</span>
        </label>
      </div>
      <div class="col-12 text-end mt-2">
        <button class="btn btn-soft" @click="clear"><i class="bi bi-eraser"></i> Limpiar filtro</button>
      </div>
    </div>
  </div>

  <div class="mb-4 glass p-3">
    <div class="row g-2">
      <div class="col-md-8"><span class="stat-chip chip-info"><i class="bi bi-hdd-stack"></i> Ruta base: <strong><?php echo htmlspecialchars($BASE_PATH_DIR); ?></strong></span></div>
      <div class="col-md-4"><span class="stat-chip chip-info"><i class="bi bi-folder2-open"></i> Carpetas EDA: <strong><?php echo count($EDA_DIRS); ?></strong></span></div>
    </div>
  </div>

  <div id="cards" class="row g-4"><!-- Tarjetas --></div>
  <div class="mt-5 text-center"><small class="text-secondary">Estados (3PP), SM instalados (status_eda) y descargas de .tar.gz por EDA.</small></div>
</div>

<!-- Modal CSV (SM instalados / 3PP) -->
<div class="modal fade" id="csvModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <div class="modal-content text-light">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-table"></i> CSV — <span id="csvTitle"></span></h5>
        <div class="d-flex gap-2">
          <a id="btnDownloadCsv" class="btn btn-dark btn-sm" href="#" download>
            <i class="bi bi-file-earmark-arrow-down"></i> Descargar CSV (original)
          </a>
          <button id="btnExportCsv" class="btn btn-outline-light btn-sm">
            <i class="bi bi-download"></i> Exportar (vista)
          </button>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
        </div>
      </div>
      <div class="modal-body">
        <!-- Buscador modal CSV -->
        <div class="modal-search">
          <i class="bi bi-search"></i>
          <input id="csvFilter" type="text" class="form-control" placeholder="Buscar SM instalado (módulo, versión, estado)…">
        </div>
        <div class="table-responsive">
          <table id="csvTable" class="table table-dark table-hover w-100">
            <thead></thead><tbody></tbody>
          </table>
          <div class="mini mt-2"><small id="csvLimitedMsg"></small></div>
        </div>
      </div>
      <div class="modal-footer"><button class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button></div>
    </div>
  </div>
</div>

<!-- Modal SM disponibles -->
<div class="modal fade" id="smModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <div class="modal-content text-light">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-archive"></i> SM disponibles — <span id="smTitle"></span></h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
      </div>
      <div class="modal-body">
        <!-- Buscador modal SM -->
        <div class="modal-search">
          <i class="bi bi-search"></i>
          <input id="smFilter" type="text" class="form-control" placeholder="Buscar SM disponible (archivo, módulo, versión)…">
        </div>

        <div id="smEmpty" class="alert alert-warning d-none">No se encontraron archivos <code>.tar.gz</code> en este EDA.</div>
        <div class="table-responsive">
          <table id="smTable" class="table table-dark table-hover w-100">
            <thead>
              <tr>
                <th>Archivo</th>
                <th>Módulo</th>
                <th>Versión</th>
                <th>Modificado</th>
                <th>Tamaño</th>
                <th>Descarga</th>
              </tr>
            </thead>
            <tbody></tbody>
          </table>
        </div>
      </div>
      <div class="modal-footer"><button class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button></div>
    </div>
  </div>
</div>

<div id="toaster" style="position:fixed;top:16px;right:16px;z-index:1080;"></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://unpkg.com/vue@3.4.27/dist/vue.global.prod.js"></script>
<script src="https://unpkg.com/aos@2.3.4/dist/aos.js"></script>
<script>
AOS.init({ once:false, duration:550, easing:'ease-out', offset: 80 });

/* ===== Toast ===== */
function showToast(msg,type){
  var id='t'+Date.now();
  var bg=(type==='ok')?'bg-success':(type==='err')?'bg-danger':(type==='warn')?'bg-warning text-dark':'bg-secondary';
  var html='<div id="'+id+'" class="toast align-items-center text-white '+bg+'" role="alert" data-bs-delay="4200" style="opacity:.95;margin-bottom:8px;">'
         +'<div class="d-flex"><div class="toast-body">'+msg+'</div>'
         +'<button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div></div>';
  document.getElementById('toaster').insertAdjacentHTML('beforeend', html);
  new bootstrap.Toast(document.getElementById(id)).show();
}
function fmtTime(ts){ if(!ts) return '—'; var d=new Date(ts*1000); return d.toLocaleString(); }
function overallClass(r){ if((r.error||0)>0) return 'crit'; if((r.warn||0)>0) return 'deg'; if((r.ok||0)>0) return 'ok'; return 'na'; }
function fmtBytes(b){
  if(!b || b<0) return '—';
  var u=['B','KB','MB','GB','TB']; var i=0; while(b>=1024 && i<u.length-1){ b/=1024; i++; }
  return b.toFixed(i?2:0)+' '+u[i];
}
function labelEDA(eda){
  switch(eda){
    case 'SMGT': return 'EDA GT';
    case 'SMSV': return 'EDA SV';
    case 'SMHN': return 'EDA HN';
    case 'SMNI': return 'EDA NI';
    case 'SMCR': return 'EDA CR';
    case 'STBYGTHN': return 'EDA STBY GT / HN';
    case 'SMSTBYSVNICR': return 'EDA STBY SV / NI / CR';
    default: return eda;
  }
}

/* ===== Auto Refresh ===== */
var AUTO = { enabled: true, id: null, ms: 60000, next: 0, tickId: null };
function updateNextTick() {
  var el = document.getElementById('nextTick');
  if (!el) return;
  if (!AUTO.enabled || !AUTO.next) { el.textContent = 'Próxima actualización en: —'; return; }
  var s = Math.max(0, Math.ceil((AUTO.next - Date.now()) / 1000));
  el.textContent = 'Próxima actualización en: ' + s + 's';
}
function startAuto() {
  stopAuto();
  if (!AUTO.enabled) return;
  AUTO.next = Date.now() + AUTO.ms;
  AUTO.id = setInterval(function () {
    loadScan();
    AUTO.next = Date.now() + AUTO.ms;
  }, AUTO.ms);
  AUTO.tickId = setInterval(updateNextTick, 1000);
  updateNextTick();
}
function stopAuto() {
  if (AUTO.id) { clearInterval(AUTO.id); AUTO.id = null; }
  if (AUTO.tickId) { clearInterval(AUTO.tickId); AUTO.tickId = null; }
  AUTO.next = 0; updateNextTick();
}

/* ===== Estado UX (Vue con fallback) ===== */
var UX = { query:'', anim:true, auto:true };
try{
  const app = Vue.createApp({
    data(){ return { query:'', anim:true, auto:true }; },
    watch:{
      query(v){ UX.query=v; filterCards(); },
      anim(v){ UX.anim=v; toggleAnimations(v); },
      auto(v){ UX.auto=v; AUTO.enabled=v; if(v){ startAuto(); } else { stopAuto(); } }
    },
    methods:{ clear(){ this.query=''; } }
  });
  app.mount('#uxApp');
} catch(e){
  (function(){
    var q  = document.getElementById('fallbackSearch');
    var ck = document.getElementById('fallbackAnim');
    var ak = document.getElementById('fallbackAuto');
    if(q){ q.addEventListener('input', function(){ UX.query=this.value||''; filterCards(); }); }
    if(ck){ ck.addEventListener('change', function(){ UX.anim=this.checked; toggleAnimations(this.checked); }); }
    if(ak){ ak.addEventListener('change', function(){ UX.auto=this.checked; AUTO.enabled=this.checked; if(this.checked){ startAuto(); } else { stopAuto(); } }); }
  })();
}
function toggleAnimations(on){
  document.querySelectorAll('[data-aos]').forEach(function(el){
    if(on){ el.setAttribute('data-aos','fade-up'); } else { el.removeAttribute('data-aos'); }
  });
}

/* ===== Render tarjetas ===== */
function renderCards(items){
  var c=document.getElementById('cards'); c.innerHTML='';
  items.forEach(function(row){
    var mtEda = row.mtime_sm ? fmtTime(row.mtime_sm) : '—';
    var mt3pp = row.mtime_3pp ? fmtTime(row.mtime_3pp) : '—';

    // Botón "Ver SM Instalados" (depende del CSV)
    var btnCsvSm = row.latest_sm
      ? '<button class="btn btn-soft btn-sm" onclick="openCsvModal(\''+encodeURIComponent(row.eda)+'\', \''+encodeURIComponent(row.latest_sm)+'\', \''+encodeURIComponent(row.latest_sm)+'\')"><i class="bi bi-filetype-csv"></i> Ver SM Instalados</button>'
      : '<button class="btn btn-soft btn-sm" disabled><i class="bi bi-filetype-csv"></i> Ver SM Instalados</button>';

    // CAMBIO 1: "Ver estado de 3PPMon" SIEMPRE visible (se habilita si hay CSV)
    var btnCsv3 = row.latest_3pp
      ? '<button class="btn btn-soft btn-sm" onclick="openCsvModal(\''+encodeURIComponent(row.eda)+'\', \''+encodeURIComponent(row.latest_3pp)+'\', \''+encodeURIComponent(row.latest_3pp)+'\')"><i class="bi bi-filetype-csv"></i> Ver estado de 3PPMon</button>'
      : '<button class="btn btn-soft btn-sm" disabled><i class="bi bi-filetype-csv"></i> Ver estado de 3PPMon</button>';

    var btnListSm = '<button class="btn btn-primary btn-sm" onclick="openSmModal(\''+encodeURIComponent(row.eda)+'\')"><i class="bi bi-archive"></i> Ver SM disponibles</button>';

    var card =
      '<div class="col-12 col-md-6 col-xl-4 eda-card" data-eda="'+row.eda+'" data-aos="fade-up">'+
        '<div class="card h-100">'+
          '<div class="card-body">'+
            '<div class="d-flex align-items-center justify-content-between mb-3">'+
              '<h5 class="m-0">'+labelEDA(row.eda)+'</h5>'+
              '<span class="overall '+overallClass(row)+' mini"><i class="bi bi-activity"></i> Salud</span>'+
            '</div>'+

            '<div class="d-flex flex-wrap gap-2 my-3">'+
              '<span class="stat-chip chip-ok">OK/UP: <strong>'+(row.ok||0)+'</strong></span>'+
              '<span class="stat-chip chip-err">ERROR/DOWN: <strong>'+(row.error||0)+'</strong></span>'+
              '<span class="stat-chip chip-warn">WARN: <strong>'+(row.warn||0)+'</strong></span>'+
              '<span class="stat-chip chip-info">INFO: <strong>'+(row.info||0)+'</strong></span>'+
              '<span class="stat-chip chip-info">Total: <strong>'+(row.total||0)+'</strong></span>'+
            '</div>'+

            '<div class="d-flex flex-column gap-2">'+
              '<div class="mini">status_eda: <strong>'+(row.latest_sm||'—')+'</strong> <span class="text-secondary"> '+mtEda+'</span></div>'+
              '<div class="mini">status3pp: <strong>'+(row.latest_3pp||'—')+'</strong> <span class="text-secondary"> '+mt3pp+'</span></div>'+
              '<div class="d-flex flex-wrap gap-2">'+ btnCsvSm + btnCsv3 + btnListSm + '</div>'+
            '</div>'+
          '</div>'+
        '</div>'+
      '</div>';

    c.insertAdjacentHTML('beforeend', card);
  });
  filterCards();
  toggleAnimations(UX.anim);
}

/* Filtro por EDA (usa etiqueta visible también) */
function filterCards(){
  var q=(UX.query||'').toLowerCase().trim();
  document.querySelectorAll('#cards .eda-card').forEach(function(el){
    var eda=(el.getAttribute('data-eda')||'').toLowerCase();
    var visibleLabel = (labelEDA(el.getAttribute('data-eda')||'')||'').toLowerCase();
    var show = !q || eda.indexOf(q) !== -1 || visibleLabel.indexOf(q) !== -1;
    el.style.display = show ? '' : 'none';
  });
}

/* ===== Carga datos ===== */
function loadScan(){
  fetch('?action=scan', {cache:'no-store'})
    .then(function(r){ return r.json(); })
    .then(function(j){
      if(!j || !j.items){ showToast('Error de escaneo','err'); return; }
      renderCards(j.items);
    })
    .catch(function(e){ console.error(e); showToast('Error escaneo','err'); });
}
document.getElementById('btnScan').addEventListener('click', loadScan);
document.getElementById('btnRefresh').addEventListener('click', loadScan);

window.addEventListener('DOMContentLoaded', function(){
  loadScan();
  AUTO.enabled = true;
  startAuto();
});

/* ===== Utilidades ===== */
function downloadView(headers, rows){
  fetch('?action=download_view_csv',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({headers:headers,rows:rows})})
   .then(function(resp){ if(!resp.ok){showToast('No se pudo exportar vista','err');return;} return resp.blob();})
   .then(function(blob){ if(!blob) return; var url=URL.createObjectURL(blob); var a=document.createElement('a'); a.href=url; a.download='vista_'+new Date().toISOString().replace(/[:.]/g,'')+'.csv'; document.body.appendChild(a); a.click(); a.remove(); setTimeout(function(){URL.revokeObjectURL(url);},1500); })
   .catch(function(e){console.error(e);showToast('Error exportando','err');});
}
function normalizeMod(s){ return (s||'').toLowerCase().replace(/\s+/g,'').trim(); }
function buildVersionCandidates(eda, version){
  var out=[(version||'').toLowerCase()];
  var edaMap = {
    'SMGT':['gt'],'SMSV':['sv'],'SMHN':['hn'],'SMNI':['ni'],'SMCR':['cr'],
    'STBYGTHN':['gt','hn'],'SMSTBYSVNICR':['sv','ni','cr']
  };
  var regs = edaMap[eda] || [];
  regs.forEach(function(r){
    out.push((version||'').toLowerCase()+'_'+r);
    out.push((version||'').toLowerCase()+'-'+r);
    out.push((version||'').toLowerCase()+'.'+r);
  });
  return Array.from(new Set(out));
}

/* ===== Modal CSV + descarga por fila + FILTRO ===== */
function openCsvModal(eda, csvRel, csvName){
  eda     = decodeURIComponent(eda||'');
  csvRel  = decodeURIComponent(csvRel||'');
  csvName = decodeURIComponent(csvName||'');

  document.getElementById('csvTitle').textContent = labelEDA(eda)+' — '+csvName;

  var dl = document.getElementById('btnDownloadCsv');
  dl.href='?action=download_csv&eda='+encodeURIComponent(eda)+'&csv='+encodeURIComponent(csvRel);

  var is3pp = /status3pp/i.test(csvRel) || /status3pp/i.test(csvName);

  fetch('?action=list_sm&eda='+encodeURIComponent(eda))
    .then(function(r){ return r.json(); })
    .then(function(list){
      var pairs = (list && list.pairs) ? list.pairs : {};

      var url='?action=csvjson&eda='+encodeURIComponent(eda)+'&csv='+encodeURIComponent(csvRel);
      fetch(url).then(function(r){return r.json()}).then(function(j){
        if(j.error){ showToast(j.error,'err'); return; }

        var thead=document.querySelector('#csvTable thead'),
            tbody=document.querySelector('#csvTable tbody');
        thead.innerHTML=''; tbody.innerHTML='';

        var idxModule=-1, idxVersion=-1;
        var tr=document.createElement('tr');
        (j.headers||[]).forEach(function(h,i){
          var txt=(h||'').toString();
          var th=document.createElement('th'); th.textContent=txt; tr.appendChild(th);
          if (idxModule<0 && txt.toLowerCase()==='module') idxModule=i;
          if (idxVersion<0 && txt.toLowerCase()==='version') idxVersion=i;
        });
        var thSm=document.createElement('th'); thSm.textContent='SM'; tr.appendChild(thSm);
        thead.appendChild(tr);

        var rowsForExport=[];
        (j.rows||[]).forEach(function(row){
          var trb=document.createElement('tr'), exp=[];
          for (var i=0;i<row.length;i++){
            var v=(row[i]==null?'':row[i]).toString();
            var td=document.createElement('td');
            if (is3pp){
              var up = /^\s*UP\s*$/i.test(v);
              var down = /^\s*DOWN\s*$/i.test(v);
              if (up) { td.innerHTML='<span class="up-tag">UP</span>'; }
              else if (down) { td.innerHTML='<span class="down-tag">DOWN</span>'; }
              else { td.textContent=v; }
            } else {
              td.textContent=v;
            }
            trb.appendChild(td);
            exp.push(v);
          }

          var tdSm=document.createElement('td');
          if (idxModule>=0 && idxVersion>=0){
            var moduleName = (row[idxModule]||'').toString().replace(/^->\s*/,'').trim();
            var version    = (row[idxVersion]||'').toString().trim();
            if (moduleName && version){
              var modKey = normalizeMod(moduleName);
              var vKeys = buildVersionCandidates(eda, version);
              var found=false, fileName='';
              for (var k=0;k<vKeys.length;k++){
                var key = modKey + '|' + vKeys[k];
                if (Object.prototype.hasOwnProperty.call(pairs, key)){
                  found=true; fileName=pairs[key]; break;
                }
              }
              if (found){
                var a=document.createElement('a');
                a.className='btn btn-primary btn-sm btn-row';
                a.textContent='Descargar';
                a.href='?action=download_sm&eda='+encodeURIComponent(eda)+'&module='+encodeURIComponent(moduleName)+'&version='+encodeURIComponent(version);
                a.title=fileName;
                tdSm.appendChild(a);
              } else {
                tdSm.innerHTML='<span class="text-secondary">—</span>';
              }
            } else {
              tdSm.innerHTML='<span class="text-secondary">—</span>';
            }
          } else {
            tdSm.innerHTML='<span class="text-secondary">—</span>';
          }
          trb.appendChild(tdSm);
          tbody.appendChild(trb);
          rowsForExport.push(exp);
        });

        document.getElementById('csvLimitedMsg').textContent = j.limited ? ('Vista limitada a <?php echo (int)$CSV_PREVIEW_LIMIT; ?> filas.') : (j.note||'');

        document.getElementById('btnExportCsv').onclick=function(){ downloadView((j.headers||[]), rowsForExport); };

        // CAMBIO 2: Filtro del modal CSV (SM instalados / 3PP)
        var csvFilter = document.getElementById('csvFilter');
        if (csvFilter){
          csvFilter.value='';
          csvFilter.oninput=function(){
            var q=(this.value||'').toLowerCase().trim();
            Array.prototype.forEach.call(document.querySelectorAll('#csvTable tbody tr'), function(tr){
              var txt = tr.textContent.toLowerCase();
              tr.style.display = !q || txt.indexOf(q)!==-1 ? '' : 'none';
            });
          };
        }

        new bootstrap.Modal(document.getElementById('csvModal')).show();
      }).catch(function(e){ console.error(e); showToast('Error cargando CSV','err'); });
    }).catch(function(e){ console.error(e); showToast('No se pudo cargar inventario de SM','err'); });
}

/* ===== Modal “SM disponibles” + FILTRO ===== */
function openSmModal(eda){
  eda = decodeURIComponent(eda||'');
  document.getElementById('smTitle').textContent = labelEDA(eda);

  var tbody = document.querySelector('#smTable tbody');
  tbody.innerHTML = '';
  document.getElementById('smEmpty').classList.add('d-none');

  fetch('?action=list_all_tars&eda='+encodeURIComponent(eda))
    .then(function(r){ return r.json(); })
    .then(function(j){
      if(!j || !j.files || !j.files.length){
        document.getElementById('smEmpty').classList.remove('d-none');
      } else {
        j.files.forEach(function(f){
          var tr = document.createElement('tr');
          tr.innerHTML =
            '<td><code>'+ (f.file || '') +'</code></td>'+
            '<td>'+ (f.module || '—') +'</td>'+
            '<td>'+ (f.version || '—') +'</td>'+
            '<td>'+ (f.mtime ? fmtTime(f.mtime) : '—') +'</td>'+
            '<td>'+ fmtBytes(f.size || 0) +'</td>'+
            '<td><a class="btn btn-primary btn-sm" href="?action=download_tar&eda='+encodeURIComponent(eda)+'&tar='+encodeURIComponent(f.file)+'"><i class="bi bi-download"></i> Descargar</a></td>';
          tbody.appendChild(tr);
        });
      }

      // CAMBIO 2: Filtro del modal SM disponibles
      var smFilter = document.getElementById('smFilter');
      if (smFilter){
        smFilter.value='';
        smFilter.oninput=function(){
          var q=(this.value||'').toLowerCase().trim();
          Array.prototype.forEach.call(document.querySelectorAll('#smTable tbody tr'), function(tr){
            var txt = tr.textContent.toLowerCase();
            tr.style.display = !q || txt.indexOf(q)!==-1 ? '' : 'none';
          });
        };
      }

      new bootstrap.Modal(document.getElementById('smModal')).show();
    })
    .catch(function(e){ console.error(e); showToast('No se pudieron listar los SM','err'); });
}
</script>
</body>
</html>
