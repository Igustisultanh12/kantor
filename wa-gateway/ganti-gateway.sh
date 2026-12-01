#!/usr/bin/env bash
# Ganti WA Gateway lama (/www/wwwroot/wa-gateway, PM2: sinden-gateway & wa-gateway2)
# dengan gateway multi-sesi dari repo kantor (wa-gateway/server.js).
#
# Pemakaian (di server, sebagai user yang menjalankan PM2):
#   bash ganti-gateway.sh [FOLDER_APP_KANTOR]
# FOLDER_APP_KANTOR = folder Laravel SISINDEN (berisi artisan & wa-gateway/server.js).
# Kalau tidak diisi, dicari otomatis di /www/wwwroot.
set -euo pipefail

OLD_DIR="/www/wwwroot/wa-gateway"
OLD_PM2_NAMES=("sinden-gateway" "wa-gateway2" "sinden-wa-gateway")
NEW_NAME="sinden-wa-gateway"
PORT=3000
STAMP="$(date +%Y%m%d-%H%M%S)"
BACKUP_DIR="$HOME/backup-wa-gateway-$STAMP"

say() { printf '\n==> %s\n' "$*"; }
die() { printf '\n[GAGAL] %s\n' "$*" >&2; exit 1; }

# 1. Cari folder app kantor
APP_DIR="${1:-}"
if [ -z "$APP_DIR" ]; then
  for f in $(find /www/wwwroot -maxdepth 3 -name artisan -type f 2>/dev/null); do
    d="$(dirname "$f")"
    if [ -f "$d/wa-gateway/server.js" ] && grep -q "Multi-Session" "$d/wa-gateway/server.js"; then
      APP_DIR="$d"; break
    fi
  done
fi
[ -n "$APP_DIR" ] || die "Folder app kantor tidak ketemu. Jalankan: bash ganti-gateway.sh /www/wwwroot/<folder-app>"
NEW_DIR="$APP_DIR/wa-gateway"
[ -f "$NEW_DIR/server.js" ] || die "$NEW_DIR/server.js tidak ada. Deploy/git pull kode terbaru dulu."
[ "$(realpath "$NEW_DIR")" != "$(realpath "$OLD_DIR" 2>/dev/null || echo x)" ] || die "Folder baru sama dengan folder lama, dibatalkan."
# Shell non-interaktif tidak memuat .bashrc: tambahkan lokasi node/pm2 yang umum (nvm, aaPanel, npm global)
export NVM_DIR="${NVM_DIR:-$HOME/.nvm}"
[ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh" >/dev/null 2>&1 || true
for d in /www/server/nodejs/*/bin "$HOME"/.nvm/versions/node/*/bin "$HOME/.npm-global/bin" /usr/local/bin /usr/bin; do
  [ -d "$d" ] && PATH="$PATH:$d"
done
export PATH
command -v node >/dev/null || die "node tidak ada di PATH"
command -v pm2  >/dev/null || die "pm2 tidak ada di PATH. Di terminal jalankan 'type pm2', lalu: PATH=<folder pm2>:\$PATH bash ganti-gateway.sh"
echo "   node: $(command -v node)  pm2: $(command -v pm2)"
say "App kantor : $APP_DIR"
say "Gateway baru: $NEW_DIR"

# 2. Backup
say "Backup ke $BACKUP_DIR"
mkdir -p "$BACKUP_DIR"
pm2 jlist > "$BACKUP_DIR/pm2-jlist.json" 2>/dev/null || true
cp -a "$HOME/.pm2/dump.pm2" "$BACKUP_DIR/dump.pm2" 2>/dev/null || true
if [ -d "$OLD_DIR" ]; then
  tar --exclude='node_modules' -czf "$BACKUP_DIR/wa-gateway-lama.tgz" -C "$(dirname "$OLD_DIR")" "$(basename "$OLD_DIR")"
  echo "   folder lama dibackup: $BACKUP_DIR/wa-gateway-lama.tgz"
fi

# 3. Pindahkan login WA lama (creds.json terbaru) ke sesi 'dinas' agar tidak perlu scan ulang
if [ ! -f "$NEW_DIR/sessions/dinas/creds.json" ] && [ -d "$OLD_DIR" ]; then
  CREDS="$(find "$OLD_DIR" -name creds.json -not -path '*/node_modules/*' -printf '%T@ %p\n' 2>/dev/null | sort -nr | head -1 | cut -d' ' -f2-)"
  if [ -n "$CREDS" ]; then
    mkdir -p "$NEW_DIR/sessions/dinas"
    cp -a "$(dirname "$CREDS")/." "$NEW_DIR/sessions/dinas/"
    echo "   login WA lama disalin dari $(dirname "$CREDS")"
  else
    echo "   tidak ada login WA lama; nanti scan QR di menu WhatsApp Web"
  fi
fi

# 4. Install dependency gateway baru
say "npm install (gateway baru)"
cd "$NEW_DIR"
if [ -f package-lock.json ]; then npm ci --omit=dev; else npm install --omit=dev; fi

# 5. Hentikan & hapus proses PM2 lama
say "Hapus proses PM2 lama"
for n in "${OLD_PM2_NAMES[@]}"; do pm2 delete "$n" >/dev/null 2>&1 && echo "   dihapus: $n" || true; done
sleep 2
if ss -ltn "sport = :$PORT" | grep -q LISTEN; then
  ss -ltnp "sport = :$PORT" || true
  die "Port $PORT masih dipakai proses lain (lihat di atas). Hentikan proses itu lalu jalankan ulang skrip ini."
fi

# 6. Jalankan gateway baru
say "Start $NEW_NAME"
PORT=$PORT pm2 start server.js --name "$NEW_NAME" --cwd "$NEW_DIR" --time
pm2 save

# 7. Verifikasi
say "Cek /status"
OK=""
for i in $(seq 1 15); do
  sleep 2
  R="$(curl -s -m 5 "http://127.0.0.1:$PORT/status" || true)"
  if echo "$R" | grep -q '"ok":true'; then OK=1; break; fi
done
echo "$R"
[ -n "$OK" ] || die "Gateway baru tidak merespon benar. Cek: pm2 logs $NEW_NAME --lines 80"

# 8. Bersihkan cache Laravel & hapus folder gateway lama
say "php artisan optimize:clear"
(cd "$APP_DIR" && php artisan optimize:clear) || echo "   (lewati: jalankan manual bila perlu)"

if [ -d "$OLD_DIR" ]; then
  say "Hapus folder lama $OLD_DIR (backup ada di $BACKUP_DIR)"
  rm -rf "$OLD_DIR" || echo "   gagal hapus (izin?) -> jalankan: sudo rm -rf $OLD_DIR"
fi

say "SELESAI. Gateway baru aktif: pm2 status $NEW_NAME"
echo "Bila status masih QR_READY / OFFLINE: buka SISINDEN > WhatsApp Web, scan QR sesi 'dinas'."
echo "Rollback: pm2 delete $NEW_NAME; tar -xzf $BACKUP_DIR/wa-gateway-lama.tgz -C /www/wwwroot;"
echo "          cp $BACKUP_DIR/dump.pm2 ~/.pm2/dump.pm2; (cd $OLD_DIR && npm install); pm2 resurrect"
