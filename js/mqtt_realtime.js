// =====================================================
// MQTT REALTIME CLIENT MENGGUNAKAN MQTT.JS - MODERN
// =====================================================

(function () {
    let client = null;
    let refreshTimer = null;
    let lastInfo = null;

    // FUNGSI AUTO-REFRESH LAYAR DENGAN DEBOUNCE SANGAT CEPAT (10ms)
    function debounceRefresh(info) {
        lastInfo = info || lastInfo;
        clearTimeout(refreshTimer);
        
        refreshTimer = setTimeout(() => {
            if (document.hidden) return;

            if (typeof window.smartParkingRealtimeRefresh === 'function') {
                window.smartParkingRealtimeRefresh(lastInfo || { event: 'mqtt_event' });
            } else {
                console.warn("[MQTT] Peringatan: Fungsi window.smartParkingRealtimeRefresh belum dibuat.");
            }
            lastInfo = null;
        }, 10); 
    }

    window.smartParkingStartMqttRealtime = function () {
        if (!window.SMARTPARKING_MQTT || typeof mqtt === 'undefined') {
            console.error("[MQTT] Gagal mulai: Library MQTT.js atau Config belum dimuat.");
            return;
        }

        if (client && client.connected) return;

        const cfg = window.SMARTPARKING_MQTT;
        const clientId = 'web_' + Math.random().toString(16).substring(2, 10) + '_' + Date.now();
        
        // PERBAIKAN URL: Membersihkan domain jika cfg.host mengandung port/path bawaan
        let cleanHost = cfg.host.split(':')[0].split('/')[0];
        let cleanPath = cfg.path.startsWith('/') ? cfg.path : '/' + cfg.path;
        
        const protocol = cfg.useSSL ? 'wss://' : 'ws://';
        const url = `${protocol}${cleanHost}:${cfg.port}${cleanPath}`;

        console.log("[MQTT] Menghubungkan ke " + url);

        client = mqtt.connect(url, {
            clientId: clientId,
            username: cfg.username,
            password: cfg.password,
            clean: true,
            connectTimeout: 5000,
            keepalive: 30,
            reconnectPeriod: 4000 
        });

        client.on('connect', () => {
            console.log("[MQTT] WebSocket Berhasil Terhubung via MQTT.js!");
            client.subscribe(cfg.topicEvent, { qos: 0 });
            client.subscribe(cfg.topicSlotState, { qos: 0 });
        });

        client.on('message', (topic, message) => {
            let payload = {};
            try {
                payload = JSON.parse(message.toString());
            } catch (e) {
                payload = { raw: message.toString() };
            }
            debounceRefresh({ topic: topic, event: payload.event || 'mqtt_event', payload: payload });
        });

        client.on('error', (err) => {
            console.error("[MQTT] Error:", err);
        });
        
        client.on('offline', () => {
            console.warn("[MQTT] Koneksi terputus. Mencoba menghubungkan kembali...");
        });
    };

    window.smartParkingStopMqttRealtime = function () {
        clearTimeout(refreshTimer);
        if (client) {
            client.end(true); 
            client = null;
            console.log("[MQTT] WebSocket Dihentikan.");
        }
    };

    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) {
            window.smartParkingStartMqttRealtime();
        } else {
            window.smartParkingStopMqttRealtime();
        }
    });

})();