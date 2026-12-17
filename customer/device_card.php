<style>
.device-card { margin-bottom: 20px; }
.device-row { display: flex; align-items: center; gap: 14px; padding: 14px 0; flex-wrap: wrap; }
.device-row + .device-row { border-top: 1px solid rgba(148,163,184,.2); }
.device-row > i { font-size: 22px; color: #3b82f6; }
.device-info { flex: 1; min-width: 170px; }
.device-info strong, .device-info code, .device-info small { display: block; }
.device-info code { color: inherit; font-size: 13px; opacity: .85; }
.device-info small, .device-empty { font-size: 12px; opacity: .7; margin: 0; }
.device-pill { padding: 6px 14px; border-radius: 99px; font-size: 12px; font-weight: 700; color: #fff; background: #64748b; }
.device-pill.online { background: #15803d; }
.device-pill.offline { background: #dc2626; }
</style>

<div class="dashboard-card device-card">
    <div class="card-heading compact">
        <div>
            <span class="card-kicker">MONITORING PERANGKAT</span>
            <h3>Perangkat Saya</h3>
        </div>
    </div>
    <div id="deviceList" aria-live="polite"><p class="device-empty">Memuat status perangkat...</p></div>
</div>

<script>
(function () {
    const list = document.getElementById('deviceList');
    const LABEL = { online: 'ONLINE', offline: 'OFFLINE', unknown: 'BELUM DIKETAHUI' };

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text) { node.textContent = text; }
        return node;
    }

    function lastSeen(seconds) {
        if (seconds === null) { return 'Belum pernah terdeteksi'; }
        const waktu = new Intl.DateTimeFormat('id-ID', {
            day: '2-digit', month: 'short', year: 'numeric',
            hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Jakarta'
        }).format(new Date(Date.now() - seconds * 1000));
        return 'Terakhir terdeteksi: ' + waktu + ' WIB';
    }

    async function load() {
        try {
            const response = await fetch('device_status.php', { cache: 'no-store', credentials: 'same-origin' });
            const data = await response.json();
            if (!response.ok) { throw new Error(data.error); }

            list.textContent = '';
            if (data.devices.length === 0) {
                list.append(el('p', 'device-empty', 'Perangkat belum didaftarkan. Hubungi CS YESNET.'));
            }
            data.devices.forEach(function (d) {
                const row = el('div', 'device-row');
                const info = el('div', 'device-info');
                info.append(el('strong', '', d.nama || 'Router'), el('code', '', d.mac), el('small', '', lastSeen(d.detik_lalu)));
                row.append(el('i', 'bi bi-router-fill'), info, el('span', 'device-pill ' + d.status, LABEL[d.status]));
                list.append(row);
            });
        } catch (error) {
            console.error('Status perangkat gagal dimuat:', error);
            list.textContent = '';
            list.append(el('p', 'device-empty', 'Status perangkat gagal dimuat.'));
        }
    }

    load();
    setInterval(load, 30000);
})();
</script>
