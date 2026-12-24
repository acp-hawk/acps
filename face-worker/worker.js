'use strict';

const fs = require('fs');
const path = require('path');
const http = require('http');
const { execFile } = require('child_process');
const { promisify } = require('util');

const sharp = require('sharp');
const tf = require('@tensorflow/tfjs');
const wasm = require('@tensorflow/tfjs-backend-wasm');
const faceapi = require('@vladmandic/face-api/dist/face-api.node-wasm.js');
const dotenv = require('dotenv');
const execFileAsync = promisify(execFile);

sharp.cache(false);
sharp.concurrency(1);

const ROOT = path.resolve(__dirname, '..');
dotenv.config({ path: path.join(ROOT, '.env') });
dotenv.config({ path: path.join(ROOT, '.env.local'), override: true });
const FACE_ENABLED = String(process.env.ENABLE_FACE_RECOGNITION || 'true').toLowerCase() === 'true';
const SANTA_ENABLED = String(process.env.ENABLE_SANTA_MODE || 'false').toLowerCase() === 'true';
const FACE_WORKER_BIND = process.env.FACE_WORKER_BIND || '0.0.0.0';
const FACE_WORKER_PORT = Number(process.env.FACE_WORKER_PORT || 3100);
const ADMIN_DIR = path.join(ROOT, 'admin');
const PHOTOS_DIR = process.env.PHOTOS_BASE_DIR
  ? path.resolve(ADMIN_DIR, process.env.PHOTOS_BASE_DIR)
  : path.join(ROOT, 'photos');
const PHOTOSTOCK_DIR = process.env.PHOTOSTOCK_BASE_DIR
  ? path.resolve(ADMIN_DIR, process.env.PHOTOSTOCK_BASE_DIR)
  : path.join(ROOT, 'photostock');
const QUEUE_DIR = path.join(PHOTOS_DIR, 'face_queue');
const STATUS_PATH = path.join(PHOTOS_DIR, 'face_status.json');
const databasePathForDate = datePath => path.join(PHOTOS_DIR, datePath, 'faces.db');
const SANTA_HOT_FOLDER = process.env.SANTA_HOT_FOLDER
  ? path.resolve(ROOT, process.env.SANTA_HOT_FOLDER)
  : path.join(PHOTOS_DIR, 'Santa');
const SANTA_FAILED_DIR = path.join(SANTA_HOT_FOLDER, 'failed');
const SANTA_STATS_PATH = path.join(PHOTOS_DIR, 'santa_watch_stats.json');
const ADMIN_IMPORT_SCRIPT = path.join(ADMIN_DIR, 'admin_import_proc.php');
const PHP_CLI = process.env.ACPS_PHP_CLI || 'C:\\UniServerZ\\core\\php83\\php.exe';
const santaBackgroundPath = path.join(PHOTOS_DIR, 'santa_bg.png');
const MODEL_DIR = path.join(__dirname, 'node_modules', '@vladmandic', 'face-api', 'model');

const MIN_FACE_WIDTH = 48;
const MIN_FACE_HEIGHT = 48;
const MIN_FACE_FALLBACK = 32;
const STALE_PROCESSING_MS = 10 * 60 * 1000;
const TODAY = () => new Date().toISOString().slice(0, 10);
const DATE_PATH = () => {
  const d = new Date();
  return `${d.getFullYear()}/${String(d.getMonth() + 1).padStart(2, '0')}/${String(d.getDate()).padStart(2, '0')}`;
};

fs.mkdirSync(PHOTOS_DIR, { recursive: true });
fs.mkdirSync(QUEUE_DIR, { recursive: true });
if (SANTA_ENABLED) {
  fs.mkdirSync(SANTA_HOT_FOLDER, { recursive: true });
  fs.mkdirSync(SANTA_FAILED_DIR, { recursive: true });
}

const pendingSantaFiles = new Map();
let santaBatchRunning = false;
let santaScanRunning = false;
let santaWatcherActive = false;
let santaFsWatcher = null;
let santaDebounceTimer = null;

function readSantaStats() {
  try {
    const saved = JSON.parse(fs.readFileSync(SANTA_STATS_PATH, 'utf8'));
    if (saved.date_path === DATE_PATH()) return saved;
  } catch (_) {}
  return { date_path: DATE_PATH(), imported_today: 0, last_image_id: null, last_import_at: null };
}

let santaWatchStats = SANTA_ENABLED ? readSantaStats() : null;

let activeBackend = 'cpu';
let workerOnline = true;
let processing = false;
let processingJob = null;
let sqlite = null;
let sqliteDatePath = '';

const DATABASE_SCHEMA = `
CREATE TABLE IF NOT EXISTS images (
  doc_key TEXT PRIMARY KEY,
  date_path TEXT NOT NULL,
  image_id TEXT NOT NULL,
  category_code TEXT,
  category_name TEXT,
  time_range TEXT,
  raw_path TEXT,
  numbered_path TEXT,
  web_path TEXT,
  exif_date TEXT,
  status TEXT NOT NULL DEFAULT 'queued',
  face_count INTEGER NOT NULL DEFAULT 0,
  candidate_faces INTEGER NOT NULL DEFAULT 0,
  rejected_small INTEGER NOT NULL DEFAULT 0,
  faces_error TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS faces (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  doc_key TEXT NOT NULL,
  date_path TEXT NOT NULL,
  image_id TEXT NOT NULL,
  face_index INTEGER NOT NULL,
  confidence REAL,
  box_x REAL,
  box_y REAL,
  box_w REAL,
  box_h REAL,
  descriptor BLOB NOT NULL,
  created_at TEXT NOT NULL,
  UNIQUE(doc_key, face_index),
  FOREIGN KEY(doc_key) REFERENCES images(doc_key) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_faces_date ON faces(date_path);
CREATE INDEX IF NOT EXISTS idx_faces_image ON faces(image_id);
CREATE INDEX IF NOT EXISTS idx_images_status ON images(status);
`;

function openSqlite(databasePath) {
  try {
    const Database = require('better-sqlite3');
    const db = new Database(databasePath);
    db.pragma('journal_mode = WAL');
    db.pragma('foreign_keys = ON');
    return {
      kind: 'better',
      db,
      exec(sql) { db.exec(sql); },
      prepare(sql) { return db.prepare(sql); },
      transaction(fn) { return db.transaction(fn); },
      close() { db.close(); }
    };
  } catch (error) {
    let DatabaseSync;
    try {
      ({ DatabaseSync } = require('node:sqlite'));
    } catch (_) {
      throw error;
    }
    const db = new DatabaseSync(databasePath);
    db.exec('PRAGMA journal_mode = WAL; PRAGMA foreign_keys = ON;');
    return {
      kind: 'node',
      db,
      exec(sql) { db.exec(sql); },
      prepare(sql) {
        const statement = db.prepare(sql);
        return {
          run(...args) { return statement.run(...args); },
          get(...args) { return statement.get(...args); },
          all(...args) { return statement.all(...args); }
        };
      },
      transaction(fn) {
        return (...args) => {
          db.exec('BEGIN');
          try { const result = fn(...args); db.exec('COMMIT'); return result; }
          catch (e) { db.exec('ROLLBACK'); throw e; }
        };
      },
      close() { db.close(); }
    };
  }
}

function ensureDailyDatabase(datePath = DATE_PATH()) {
  if (sqlite && sqliteDatePath === datePath) return sqlite;
  if (sqlite && processing) return sqlite;

  if (sqlite) sqlite.close();
  const databasePath = databasePathForDate(datePath);
  fs.mkdirSync(path.dirname(databasePath), { recursive: true });
  sqlite = openSqlite(databasePath);
  sqliteDatePath = datePath;
  activeBackend = sqlite.kind;
  sqlite.exec(DATABASE_SCHEMA);
  return sqlite;
}

ensureDailyDatabase();

const now = () => new Date().toISOString();

function atomicWriteJson(filePath, value) {
  const tmp = `${filePath}.${process.pid}.tmp`;
  fs.writeFileSync(tmp, JSON.stringify(value, null, 2));
  fs.renameSync(tmp, filePath);
}

function getStatusCounts() {
  const datePath = DATE_PATH();
  ensureDailyDatabase(datePath);
  if (SANTA_ENABLED && santaWatchStats.date_path !== datePath) {
    santaWatchStats = { date_path: datePath, imported_today: 0, last_image_id: null, last_import_at: null };
  }
  const counts = {
    enabled: true,
    worker_online: workerOnline,
    backend: activeBackend,
    date_path: datePath,
    queued: 0,
    processing: 0,
    done_today: 0,
    failed_today: 0,
    detected_today: 0,
    queue_controls: true,
    processing_job: null,
    oldest_queued: null,
    recent_failed: [],
    stale_processing_after_seconds: Math.floor(STALE_PROCESSING_MS / 1000),
    updated_at: now()
  };
  if (SANTA_ENABLED) {
    counts.santa_watch = {
      folder: SANTA_HOT_FOLDER,
      active: santaWatcherActive,
      imported_today: santaWatchStats.imported_today || 0,
      last_image_id: santaWatchStats.last_image_id || null,
      last_import_at: santaWatchStats.last_import_at || null
    };
  }
  counts.queued = sqlite.prepare("SELECT COUNT(*) AS c FROM images WHERE date_path=? AND status='queued'").get(datePath).c;
  counts.processing = sqlite.prepare("SELECT COUNT(*) AS c FROM images WHERE date_path=? AND status='processing'").get(datePath).c;
  counts.done_today = sqlite.prepare("SELECT COUNT(*) AS c FROM images WHERE date_path=? AND status IN ('ok','zero')").get(datePath).c;
  counts.failed_today = sqlite.prepare("SELECT COUNT(*) AS c FROM images WHERE date_path=? AND status='failed'").get(datePath).c;
  counts.detected_today = sqlite.prepare("SELECT COALESCE(SUM(face_count),0) AS c FROM images WHERE date_path=?").get(datePath).c;

  const activeRow = sqlite.prepare("SELECT image_id,updated_at FROM images WHERE date_path=? AND status='processing' ORDER BY updated_at DESC LIMIT 1").get(datePath);
  if (activeRow) {
    const startedAt = processingJob && processingJob.image_id === activeRow.image_id
      ? processingJob.started_at
      : activeRow.updated_at;
    const startedMs = Date.parse(startedAt);
    counts.processing_job = {
      image_id: activeRow.image_id,
      started_at: startedAt,
      elapsed_seconds: Number.isFinite(startedMs) ? Math.max(0, Math.floor((Date.now() - startedMs) / 1000)) : null
    };
  }

  const oldestQueued = sqlite.prepare("SELECT image_id,created_at FROM images WHERE date_path=? AND status='queued' ORDER BY created_at ASC LIMIT 1").get(datePath);
  if (oldestQueued) {
    const createdMs = Date.parse(oldestQueued.created_at);
    counts.oldest_queued = {
      image_id: oldestQueued.image_id,
      created_at: oldestQueued.created_at,
      age_seconds: Number.isFinite(createdMs) ? Math.max(0, Math.floor((Date.now() - createdMs) / 1000)) : null
    };
  }

  counts.recent_failed = sqlite.prepare("SELECT image_id,faces_error,updated_at FROM images WHERE date_path=? AND status='failed' ORDER BY updated_at DESC LIMIT 10")
    .all(datePath)
    .map(row => ({
      image_id: row.image_id,
      error: row.faces_error,
      updated_at: row.updated_at
    }));
  return counts;
}

function updateStatus() {
  atomicWriteJson(STATUS_PATH, getStatusCounts());
}

function saveSantaStats() {
  if (!SANTA_ENABLED) return;
  atomicWriteJson(SANTA_STATS_PATH, santaWatchStats);
  updateStatus();
}

async function initBackend() {
  try {
    wasm.setWasmPaths(path.join(__dirname, 'node_modules', '@tensorflow', 'tfjs-backend-wasm', 'dist') + path.sep);
  } catch (_) {}
  try {
    await tf.setBackend('wasm');
    await tf.ready();
    activeBackend = tf.getBackend() === 'wasm' ? 'wasm' : tf.getBackend();
  } catch (error) {
    await tf.setBackend('cpu');
    await tf.ready();
    activeBackend = 'cpu';
  }

  await faceapi.nets.ssdMobilenetv1.loadFromDisk(MODEL_DIR);
  await faceapi.nets.faceLandmark68Net.loadFromDisk(MODEL_DIR);
  await faceapi.nets.faceRecognitionNet.loadFromDisk(MODEL_DIR);
}

function backfillExistingRawImages() {
  ensureDailyDatabase();
  const locationSlug = process.env.LOCATION_SLUG || 'hawksnest';
  const photosRoot = PHOTOS_DIR;
  const datePath = DATE_PATH();
  const rawFiles = [];

  function walk(directory) {
    if (!fs.existsSync(directory)) return;
    for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
      const full = path.join(directory, entry.name);
      if (entry.isDirectory()) walk(full);
      else if (/\.jpg$/i.test(entry.name) && /[/\\]raw[/\\][^/\\]+\.jpg$/i.test(full)) rawFiles.push(full);
    }
  }

  walk(path.join(photosRoot, datePath));
  const insert = sqlite.prepare(`INSERT INTO images
    (doc_key,date_path,image_id,category_code,category_name,time_range,raw_path,numbered_path,web_path,exif_date,status,face_count,candidate_faces,rejected_small,faces_error,created_at,updated_at)
    VALUES (@doc_key,@date_path,@image_id,'', '', '',@raw_path,@numbered_path,@web_path,'','queued',0,0,0,NULL,@created_at,@updated_at)
    ON CONFLICT(doc_key) DO UPDATE SET raw_path=excluded.raw_path,numbered_path=excluded.numbered_path,web_path=excluded.web_path,updated_at=excluded.updated_at`);

  let changed = false;
  for (const rawPath of rawFiles) {
    const imageId = path.basename(rawPath, path.extname(rawPath)).replace(/[^0-9]/g, '');
    if (!imageId) continue;
    const base = rawPath.replace(/[\\/]raw[\\/][^\\/]+\.jpg$/i, '');
    const numberedPath = path.join(base, 'numbered', imageId + '.jpg');
    const webPath = path.join(ROOT, 'photostock', imageId + '.jpg');
    const docKey = `${locationSlug}_${datePath.replace(/\//g, '-')}__${imageId}`;
    insert.run({
      doc_key: docKey,
      date_path: datePath,
      image_id: imageId,
      raw_path: rawPath,
      numbered_path: fs.existsSync(numberedPath) ? numberedPath : '',
      web_path: fs.existsSync(webPath) ? webPath : '',
      created_at: now(),
      updated_at: now()
    });
    changed = true;
  }
  if (changed) updateStatus();
}

function ingestQueueFiles() {
  const datePath = DATE_PATH();
  ensureDailyDatabase(datePath);
  if (sqliteDatePath !== datePath) return;
  const files = fs.readdirSync(QUEUE_DIR).filter(name => name.endsWith('.json')).sort();
  const insert = sqlite.prepare(`INSERT INTO images
    (doc_key,date_path,image_id,category_code,category_name,time_range,raw_path,numbered_path,web_path,exif_date,status,face_count,candidate_faces,rejected_small,faces_error,created_at,updated_at)
    VALUES (@doc_key,@date_path,@image_id,@category_code,@category_name,@time_range,@raw_path,@numbered_path,@web_path,@exif_date,'queued',0,0,0,NULL,@created_at,@updated_at)
    ON CONFLICT(doc_key) DO UPDATE SET
      date_path=excluded.date_path,image_id=excluded.image_id,category_code=excluded.category_code,
      category_name=excluded.category_name,time_range=excluded.time_range,raw_path=excluded.raw_path,
      numbered_path=excluded.numbered_path,web_path=excluded.web_path,exif_date=excluded.exif_date,
      status='queued',updated_at=excluded.updated_at`);

  let changed = false;
  for (const name of files) {
    const full = path.join(QUEUE_DIR, name);
    try {
      const job = JSON.parse(fs.readFileSync(full, 'utf8'));
      if (!job.doc_key || !job.raw_path) throw new Error('Invalid face job');
      if (job.date_path !== datePath) continue;
      if (!fs.existsSync(job.raw_path)) throw new Error('Face job source image is missing');
      job.created_at = job.created_at || now();
      job.updated_at = now();
      insert.run(job);
      fs.unlinkSync(full);
      changed = true;
    } catch (error) {
      if (fs.existsSync(full)) {
        const retry = `${full}.error`;
        try { fs.renameSync(full, retry); } catch (_) {}
      }
    }
  }
  if (changed) updateStatus();
}

async function prepareTensor(buffer) {
  const { data, info } = await sharp(buffer)
    .rotate()
    .resize(1024, 1024, { fit: 'inside', withoutEnlargement: true })
    .removeAlpha()
    .raw()
    .toBuffer({ resolveWithObject: true });
  const intData = new Int32Array(data.length);
  for (let i = 0; i < data.length; i++) intData[i] = data[i];
  return { tensor: tf.tensor3d(intData, [info.height, info.width, 3], 'int32'), width: info.width, height: info.height };
}

async function detectImage(buffer) {
  tf.engine().startScope();
  try {
    const prepared = await prepareTensor(buffer);
    const detections = await faceapi
      .detectAllFaces(prepared.tensor, new faceapi.SsdMobilenetv1Options({ minConfidence: 0.4 }))
      .withFaceLandmarks()
      .withFaceDescriptors();
    prepared.tensor.dispose();
    return { detections, canvasWidth: prepared.width, canvasHeight: prepared.height };
  } finally {
    tf.engine().endScope();
  }
}

async function processNext() {
  if (processing) return;
  const datePath = DATE_PATH();
  ensureDailyDatabase(datePath);
  ingestQueueFiles();
  const row = sqlite.prepare("SELECT * FROM images WHERE date_path=? AND status='queued' ORDER BY created_at ASC LIMIT 1").get(datePath);
  if (!row) return;

  processing = true;
  processingJob = { image_id: row.image_id, started_at: now() };
  sqlite.prepare("UPDATE images SET status='processing', updated_at=? WHERE doc_key=?").run(now(), row.doc_key);
  updateStatus();

  try {
    const buffer = fs.readFileSync(row.raw_path);
    const result = await detectImage(buffer);

    let valid = [];
    let candidateFaces = result.detections.length;
    let rejectedSmall = 0;

    for (const detection of result.detections) {
      const box = detection.detection.box;
      if (box.width >= MIN_FACE_WIDTH && box.height >= MIN_FACE_HEIGHT) {
        valid.push(detection);
      } else {
        rejectedSmall++;
      }
    }

    if (valid.length === 0) {
      const fallback = result.detections.filter(detection => {
        const box = detection.detection.box;
        return box.width >= MIN_FACE_FALLBACK && box.height >= MIN_FACE_FALLBACK;
      });
      valid = fallback;
    }

    const transaction = sqlite.transaction(() => {
      sqlite.prepare('DELETE FROM faces WHERE doc_key=?').run(row.doc_key);
      const insertFace = sqlite.prepare(`INSERT INTO faces
        (doc_key,date_path,image_id,face_index,confidence,box_x,box_y,box_w,box_h,descriptor,created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)`);
      valid.forEach((detection, faceIndex) => {
        const descriptor = detection.descriptor;
        const bytes = Buffer.from(descriptor.buffer, descriptor.byteOffset, descriptor.byteLength);
        const box = detection.detection.box;
        insertFace.run(row.doc_key, row.date_path, row.image_id, faceIndex,
          detection.detection.score, box.x, box.y, box.width, box.height, bytes, now());
      });
      sqlite.prepare(`UPDATE images SET status=?,face_count=?,candidate_faces=?,rejected_small=?,faces_error=?,updated_at=? WHERE doc_key=?`)
        .run(valid.length > 0 ? 'ok' : 'zero', valid.length, candidateFaces, rejectedSmall, null, now(), row.doc_key);
    });
    transaction();
  } catch (error) {
    sqlite.prepare("UPDATE images SET status='failed',faces_error=?,updated_at=? WHERE doc_key=?")
      .run(String(error && error.message ? error.message : error), now(), row.doc_key);
  } finally {
    processing = false;
    processingJob = null;
    if (sqliteDatePath !== DATE_PATH()) ensureDailyDatabase(DATE_PATH());
    updateStatus();
  }
}

function retryStalledJobs() {
  if (processing) {
    const error = new Error('Cannot retry while a face image is actively processing.');
    error.statusCode = 409;
    throw error;
  }

  const datePath = DATE_PATH();
  ensureDailyDatabase(datePath);
  const cutoff = new Date(Date.now() - STALE_PROCESSING_MS).toISOString();
  const result = sqlite.prepare(`UPDATE images
    SET status='queued',faces_error=NULL,updated_at=?
    WHERE date_path=? AND (status='failed' OR (status='processing' AND updated_at<=?))`)
    .run(now(), datePath, cutoff);

  if (result.changes > 0) updateStatus();
  return { requeued: result.changes, counts: getStatusCounts() };
}

function processQueueTick() {
  return processNext();
}

function getCurrentSelTime(date = new Date()) {
  const hour = date.getHours();
  if (hour < 8) return '8:00:01';
  if (hour >= 22) return '20:00:01';
  const slotHour = Math.floor(hour / 2) * 2;
  return `${slotHour}:00:01`;
}

function isSantaJpegName(name) {
  return !name.startsWith('.') && !name.startsWith('~') && /\.jpe?g$/i.test(name);
}

function quarantineSantaFile(filePath, reason) {
  const name = path.basename(filePath);
  let destination = path.join(SANTA_FAILED_DIR, name);
  if (fs.existsSync(destination)) destination = path.join(SANTA_FAILED_DIR, `${Date.now()}_${name}`);
  try {
    fs.renameSync(filePath, destination);
    pendingSantaFiles.delete(filePath);
    console.warn(`[Santa watcher] Quarantined ${name}: ${reason}`);
  } catch (error) {
    console.warn(`[Santa watcher] Could not quarantine ${name}: ${error.message}`);
  }
}

function checkJpegEoi(filePath) {
  let fd;
  try {
    fd = fs.openSync(filePath, 'r+');
    const stat = fs.fstatSync(fd);
    if (stat.size < 2) return { ok: false, error: 'JPEG is too short' };
    const length = Math.min(16, stat.size);
    const tail = Buffer.alloc(length);
    fs.readSync(fd, tail, 0, length, stat.size - length);
    let end = tail.length;
    while (end > 0 && tail[end - 1] === 0x00) end--;
    return end >= 2 && tail[end - 2] === 0xff && tail[end - 1] === 0xd9
      ? { ok: true }
      : { ok: false, error: 'JPEG EOI marker not present yet' };
  } catch (error) {
    if (['EBUSY', 'EPERM', 'EACCES'].includes(error.code)) {
      return { ok: false, busy: true, error: 'Camera still has the file open' };
    }
    return { ok: false, error: error.message };
  } finally {
    if (fd !== undefined) {
      try { fs.closeSync(fd); } catch (_) {}
    }
  }
}

async function validateSantaJpeg(filePath) {
  const metadata = await sharp(filePath, { failOn: 'error' }).metadata();
  if (metadata.format !== 'jpeg' || !metadata.width || !metadata.height) {
    throw new Error('File is not a readable JPEG');
  }
}

function moveFileWithFallback(source, destination) {
  try {
    fs.renameSync(source, destination);
  } catch (error) {
    if (!['EXDEV', 'EPERM', 'EACCES', 'EBUSY'].includes(error.code)) throw error;
    fs.copyFileSync(source, destination, fs.constants.COPYFILE_EXCL);
    fs.unlinkSync(source);
  }
}

async function processSantaBatch(readyFiles) {
  if (!SANTA_ENABLED || santaBatchRunning || readyFiles.length === 0) return;
  santaBatchRunning = true;
  const token = `santa_auto_${Date.now()}_${Math.random().toString(16).slice(2, 10)}`;
  const incomingRoot = path.join(ADMIN_DIR, 'incoming');
  const stagingDir = path.join(incomingRoot, token);
  const paramsPath = path.join(incomingRoot, `params_${token}.json`);
  const movedFiles = [];

  try {
    fs.mkdirSync(stagingDir, { recursive: true });
    for (const item of readyFiles) {
      const destination = path.join(stagingDir, item.name);
      moveFileWithFallback(item.path, destination);
      movedFiles.push({ ...item, stagedPath: destination });
      pendingSantaFiles.delete(item.path);
    }

    const params = {
      token,
      custom_target: '005',
      selTime: getCurrentSelTime(),
      source: 'santa_hotfolder'
    };
    const tempParamsPath = `${paramsPath}.${process.pid}.tmp`;
    fs.writeFileSync(tempParamsPath, JSON.stringify(params), { flag: 'wx' });
    fs.renameSync(tempParamsPath, paramsPath);

    if (!fs.existsSync(PHP_CLI)) throw new Error(`PHP CLI not found: ${PHP_CLI}`);
    const { stdout } = await execFileAsync(PHP_CLI, [
      '-d', 'register_argc_argv=1',
      ADMIN_IMPORT_SCRIPT,
      token
    ], { cwd: ADMIN_DIR, windowsHide: true, maxBuffer: 1024 * 1024 });

    const jsonMatch = String(stdout).match(/\{[\s\S]*\}/);
    const result = jsonMatch ? JSON.parse(jsonMatch[0]) : null;
    if (!result || result.success !== true) {
      throw new Error(result && result.message ? result.message : `PHP importer returned no success response: ${String(stdout).slice(-400)}`);
    }

    const imported = Number(result.processed || movedFiles.length);
    if (santaWatchStats.date_path !== DATE_PATH()) {
      santaWatchStats = { date_path: DATE_PATH(), imported_today: 0, last_image_id: null, last_import_at: null };
    }
    santaWatchStats.imported_today = Number(santaWatchStats.imported_today || 0) + imported;
    santaWatchStats.last_image_id = result.last_image_id || santaWatchStats.last_image_id || null;
    santaWatchStats.last_import_at = now();
    saveSantaStats();
    console.log(`[Santa watcher] Imported ${imported} image(s)`);

    ingestQueueFiles();
    await processQueueTick();
  } catch (error) {
    console.error(`[Santa watcher] Batch ${token} failed: ${error.message}`);
    for (const item of movedFiles) {
      if (!fs.existsSync(item.stagedPath)) continue;
      try {
        moveFileWithFallback(item.stagedPath, item.path);
        pendingSantaFiles.delete(item.path);
      } catch (restoreError) {
        console.error(`[Santa watcher] Could not restore ${item.name}: ${restoreError.message}`);
      }
    }
    try { if (fs.existsSync(paramsPath)) fs.unlinkSync(paramsPath); } catch (_) {}
    try { if (fs.existsSync(stagingDir) && fs.readdirSync(stagingDir).length === 0) fs.rmdirSync(stagingDir); } catch (_) {}
  } finally {
    santaBatchRunning = false;
    updateStatus();
  }
}

async function scanSantaHotFolder() {
  if (!SANTA_ENABLED || santaScanRunning || santaBatchRunning) return;
  santaScanRunning = true;
  const readyFiles = [];
  const observed = new Set();
  const checkAt = Date.now();

  try {
    const entries = await fs.promises.readdir(SANTA_HOT_FOLDER, { withFileTypes: true });
    for (const entry of entries) {
      if (!entry.isFile() || !isSantaJpegName(entry.name)) continue;
      const filePath = path.join(SANTA_HOT_FOLDER, entry.name);
      observed.add(filePath);
      let stat;
      try { stat = await fs.promises.stat(filePath); }
      catch (_) { continue; }
      if (stat.size <= 1024) continue;

      let pending = pendingSantaFiles.get(filePath);
      if (!pending) {
        pending = { size: stat.size, mtimeMs: stat.mtimeMs, lastChangedAt: checkAt, lastValidationAt: 0, lastError: '' };
        pendingSantaFiles.set(filePath, pending);
        continue;
      }
      if (pending.size !== stat.size || pending.mtimeMs !== stat.mtimeMs) {
        pending.size = stat.size;
        pending.mtimeMs = stat.mtimeMs;
        pending.lastChangedAt = checkAt;
        pending.lastError = '';
        continue;
      }
      if (checkAt - pending.lastChangedAt < 450) continue;

      const eoi = checkJpegEoi(filePath);
      if (!eoi.ok) {
        pending.lastError = eoi.error;
        if (!eoi.busy && checkAt - pending.lastChangedAt >= 30000) quarantineSantaFile(filePath, eoi.error);
        continue;
      }
      if (checkAt - pending.lastValidationAt >= 2000) {
        pending.lastValidationAt = checkAt;
        try { await validateSantaJpeg(filePath); }
        catch (error) {
          pending.lastError = error.message;
          if (checkAt - pending.lastChangedAt >= 30000) quarantineSantaFile(filePath, error.message);
          continue;
        }
      } else if (pending.lastError) {
        continue;
      }
      readyFiles.push({ path: filePath, name: entry.name, mtimeMs: stat.mtimeMs });
    }

    for (const filePath of pendingSantaFiles.keys()) {
      if (!observed.has(filePath) && !fs.existsSync(filePath)) pendingSantaFiles.delete(filePath);
    }
    readyFiles.sort((a, b) => a.mtimeMs - b.mtimeMs || a.name.localeCompare(b.name));
  } catch (error) {
    console.error(`[Santa watcher] Scan failed: ${error.message}`);
  } finally {
    santaScanRunning = false;
  }
  if (readyFiles.length && !santaBatchRunning) await processSantaBatch(readyFiles);
}

function startSantaHotFolderWatcher() {
  if (!SANTA_ENABLED || santaWatcherActive) return;
  santaWatcherActive = true;
  fs.mkdirSync(SANTA_HOT_FOLDER, { recursive: true });
  fs.mkdirSync(SANTA_FAILED_DIR, { recursive: true });
  try {
    santaFsWatcher = fs.watch(SANTA_HOT_FOLDER, () => {
      clearTimeout(santaDebounceTimer);
      santaDebounceTimer = setTimeout(() => scanSantaHotFolder(), 450);
    });
    santaFsWatcher.on('error', error => console.warn(`[Santa watcher] fs.watch error: ${error.message}`));
  } catch (error) {
    console.warn(`[Santa watcher] fs.watch unavailable: ${error.message}`);
  }
  scanSantaHotFolder().catch(error => console.error(`[Santa watcher] Initial scan failed: ${error.message}`));
  setInterval(() => scanSantaHotFolder().catch(error => console.error(`[Santa watcher] Poll failed: ${error.message}`)), 1000);
  updateStatus();
  console.log(`[Santa watcher] Active at ${SANTA_HOT_FOLDER}`);
}

function cosineOrEuclidean(a, b) {
  let sum = 0;
  for (let i = 0; i < 128; i++) {
    const delta = a[i] - b[i];
    sum += delta * delta;
  }
  return Math.sqrt(sum);
}

async function descriptorsFromBuffer(buffer) {
  const result = await detectImage(buffer);
  return result.detections
    .map(d => d.descriptor)
    .filter((descriptor, index) => {
      const box = result.detections[index].detection.box;
      return box.width >= MIN_FACE_WIDTH && box.height >= MIN_FACE_HEIGHT;
    });
}

async function search(reqBody) {
  let references = [];
  const requestedDatePath = reqBody.datePath ? String(reqBody.datePath).replace(/[^0-9/]/g, '') : '';
  const datePath = DATE_PATH();
  if (requestedDatePath && requestedDatePath !== datePath) return [];
  ensureDailyDatabase(datePath);
  const threshold = Math.max(0.01, Math.min(2.0, Number(reqBody.threshold || 0.55)));
  const limit = Math.max(1, Math.min(500, Number(reqBody.limit || 60)));

  if (reqBody.imageBase64) {
    const comma = String(reqBody.imageBase64).indexOf(',');
    const base64 = comma >= 0 ? String(reqBody.imageBase64).slice(comma + 1) : String(reqBody.imageBase64);
    references = await descriptorsFromBuffer(Buffer.from(base64, 'base64'));
  } else if (reqBody.referenceImageId) {
    const imageId = String(reqBody.referenceImageId).replace(/[^0-9]/g, '');
    const imageRows = sqlite.prepare('SELECT doc_key FROM images WHERE image_id=? AND date_path=? LIMIT 1').all(imageId, datePath);
    for (const imageRow of imageRows) {
      const faceRows = sqlite.prepare('SELECT descriptor FROM faces WHERE doc_key=? ORDER BY face_index').all(imageRow.doc_key);
      for (const faceRow of faceRows) {
        references.push(new Float32Array(faceRow.descriptor.buffer, faceRow.descriptor.byteOffset, 128));
      }
    }
  }

  if (references.length === 0) return [];

  const faceRows = sqlite.prepare(`SELECT f.*, i.category_code,i.category_name,i.time_range,i.numbered_path,i.web_path
    FROM faces f LEFT JOIN images i ON i.doc_key=f.doc_key WHERE f.date_path=?`).all(datePath);

  const bestByImage = new Map();
  for (const faceRow of faceRows) {
    const candidate = new Float32Array(faceRow.descriptor.buffer, faceRow.descriptor.byteOffset, 128);
    let distance = Infinity;
    for (const reference of references) {
      distance = Math.min(distance, cosineOrEuclidean(reference, candidate));
    }
    if (distance <= threshold) {
      const existing = bestByImage.get(faceRow.image_id);
      if (!existing || distance < existing.distance) {
        bestByImage.set(faceRow.image_id, {
          imageId: faceRow.image_id,
          distance,
          similarityPct: Math.max(0, Math.min(100, Math.round((1 - (distance / 1.0)) * 100))),
          category: faceRow.category_name || faceRow.category_code || '',
          timeRange: faceRow.time_range || '',
          numberedPath: (faceRow.numbered_path || '').replace(/[\\/]+raw[\\/]+([^\\/]+\.jpg)$/i, '/numbered/$1'),
          webPath: faceRow.web_path || ''
        });
      }
    }
  }

  return Array.from(bestByImage.values()).sort((a, b) => a.distance - b.distance).slice(0, limit);
}

function readJson(req) {
  return new Promise((resolve, reject) => {
    let body = '';
    req.on('data', chunk => {
      body += chunk;
      if (body.length > 10 * 1024 * 1024) {
        req.destroy();
        reject(new Error('Request too large'));
      }
    });
    req.on('end', () => {
      if (!body) return resolve({});
      try { resolve(JSON.parse(body)); } catch (error) { reject(error); }
    });
  });
}

function isPathInside(basePath, targetPath) {
  const relative = path.relative(path.resolve(basePath), path.resolve(targetPath));
  return relative !== '' && !relative.startsWith('..' + path.sep) && relative !== '..' && !path.isAbsolute(relative);
}

async function compositeSantaPhotostock(sourcePath, backgroundPath, outputPath) {
  const source = path.resolve(String(sourcePath || ''));
  const background = path.resolve(String(backgroundPath || ''));
  const output = path.resolve(String(outputPath || ''));
  if (!isPathInside(PHOTOS_DIR, source) || !isPathInside(PHOTOS_DIR, background) || !isPathInside(PHOTOSTOCK_DIR, output)) {
    throw new Error('Santa composite paths are outside configured photo roots');
  }
  if (!/\.jpe?g$/i.test(source) || path.basename(background).toLowerCase() !== 'santa_bg.png' || !/\.jpe?g$/i.test(output)) {
    throw new Error('Invalid Santa composite file types');
  }
  if (!fs.existsSync(source) || !fs.existsSync(background) || !fs.existsSync(path.dirname(output))) {
    throw new Error('Santa composite source, background, or output directory is missing');
  }
  const sourceMetadata = await sharp(source, { failOn: 'error' }).metadata();
  if (sourceMetadata.format !== 'jpeg' || !sourceMetadata.width || !sourceMetadata.height) {
    throw new Error('Expected a readable JPEG source image');
  }
  const width = sourceMetadata.width;
  const height = sourceMetadata.height;
  const mask = await sharp(source)
    .removeAlpha()
    .recomb([
      [-0.5, 1, -0.5],
      [-0.5, 1, -0.5],
      [-0.5, 1, -0.5]
    ])
    .extractChannel(0)
    .linear(-3.5, 305)
    .raw()
    .toBuffer();
  const foregroundPng = await sharp(source)
    .joinChannel(mask, { raw: { width, height, channels: 1 } })
    .png()
    .toBuffer();
  const backgroundPng = await sharp(background)
    .resize(width, height, { fit: 'cover', position: 'centre' })
    .png()
    .toBuffer();
  await sharp(foregroundPng)
    .composite([{ input: backgroundPng, blend: 'dest-over' }])
    .jpeg({ quality: 100, chromaSubsampling: '4:4:4' })
    .toFile(output);
  return { width, height, output };
}

const server = http.createServer(async (req, res) => {
  res.setHeader('Content-Type', 'application/json');
  res.setHeader('Cache-Control', 'no-store');

  try {
    const remote = String(req.socket.remoteAddress || '');
    const privateLan = remote === '127.0.0.1' || remote === '::1'
      || remote.startsWith('10.') || remote.startsWith('192.168.')
      || /^172\.(1[6-9]|2\d|3[01])\./.test(remote)
      || remote.startsWith('::ffff:192.168.')
      || remote.startsWith('::ffff:10.')
      || /^::ffff:172\.(1[6-9]|2\d|3[01])\./.test(remote);
    if (!privateLan) {
      res.statusCode = 403;
      res.end(JSON.stringify({ ok: false, message: 'Private network access required.' }));
      return;
    }
    if (req.method === 'GET' && req.url === '/health') {
      const health = {
        ok: true,
        worker_online: true,
        backend: activeBackend,
        db: databasePathForDate(sqliteDatePath || DATE_PATH()),
        updated_at: now()
      };
      if (SANTA_ENABLED) health.santa_watch = getStatusCounts().santa_watch;
      res.end(JSON.stringify(health));
      return;
    }
    if (req.method === 'GET' && req.url === '/stats') {
      res.end(JSON.stringify(getStatusCounts()));
      return;
    }
    if (req.method === 'POST' && (req.url === '/wake' || req.url === '/enqueue')) {
      if (!FACE_ENABLED) {
        res.statusCode = 503;
        res.end(JSON.stringify({ ok: false, message: 'Facial recognition is disabled.' }));
        return;
      }
      readJson(req).catch(() => {});
      ingestQueueFiles();
      const wasProcessing = processing;
      processNext().catch(error => console.error(`[Face queue] Wake failed: ${error.message}`));
      res.end(JSON.stringify({ ok: true, started: !wasProcessing && processing, counts: getStatusCounts() }));
      return;
    }
    if (req.method === 'POST' && req.url === '/retry-stalled') {
      if (!FACE_ENABLED) {
        res.statusCode = 503;
        res.end(JSON.stringify({ ok: false, message: 'Facial recognition is disabled.' }));
        return;
      }
      const result = retryStalledJobs();
      if (result.requeued > 0) {
        processNext().catch(error => console.error(`[Face queue] Retry failed: ${error.message}`));
      }
      res.end(JSON.stringify({ ok: true, ...result }));
      return;
    }
    if (req.method === 'POST' && req.url === '/restart') {
      res.statusCode = 202;
      res.once('finish', () => {
        console.log('[Face queue] Restart requested from the admin queue monitor.');
        setTimeout(() => {
          server.close(() => {
            if (sqlite) {
              try {
                sqlite.close();
              } catch (error) {
                console.error(`[Face queue] Database close during restart failed: ${error.message}`);
              }
            }
            process.exit(0);
          });
          if (typeof server.closeAllConnections === 'function') server.closeAllConnections();
        }, 250);
      });
      res.end(JSON.stringify({ ok: true, restarting: true, message: 'Worker is restarting; active work will be re-queued on startup.' }));
      return;
    }
    if (req.method === 'POST' && req.url === '/search') {
      const body = await readJson(req);
      const matches = await search(body);
      res.end(JSON.stringify({ ok: true, matches, backend: activeBackend }));
      return;
    }
    if (SANTA_ENABLED && req.method === 'POST' && req.url === '/composite-santa') {
      const body = await readJson(req);
      const result = await compositeSantaPhotostock(body.source_path, body.background_path, body.output_path);
      res.end(JSON.stringify({ ok: true, ...result }));
      return;
    }
    res.statusCode = 404;
    res.end(JSON.stringify({ ok: false, message: 'Not found' }));
  } catch (error) {
    res.statusCode = Number.isInteger(error.statusCode) ? error.statusCode : 500;
    res.end(JSON.stringify({ ok: false, message: String(error.message || error) }));
  }
});

(async () => {
  try {
    await initBackend();
    workerOnline = true;
    sqlite.prepare("UPDATE images SET status='queued', updated_at=? WHERE date_path=? AND status='processing'").run(now(), DATE_PATH());
    backfillExistingRawImages();
    ingestQueueFiles();
    updateStatus();
    server.on('error', error => {
      if (error.code === 'EADDRINUSE') {
        console.error(`Face worker port ${FACE_WORKER_PORT} is already in use; stopping duplicate worker.`);
        process.exit(98);
      }
      console.error(`Face worker server failed: ${error.message}`);
      process.exit(1);
    });
    server.listen(FACE_WORKER_PORT, FACE_WORKER_BIND, () => {
      console.log(`ACPS face worker listening at ${FACE_WORKER_BIND}:${FACE_WORKER_PORT} (backend=${activeBackend})`);
      if (SANTA_ENABLED) startSantaHotFolderWatcher();
    });
    setInterval(() => {
      ingestQueueFiles();
      processNext().catch(error => console.error(`[Face queue] Processing tick failed: ${error.message}`));
    }, 800);
  } catch (error) {
    workerOnline = false;
    updateStatus();
    console.error(error);
    process.exitCode = 1;
  }
})();
