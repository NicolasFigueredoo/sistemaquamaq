<?php

return [

    /*
    | Zona horaria para mostrar fechas en el panel. La base guarda todo en UTC.
    */
    'display_timezone' => env('TELEMETRY_DISPLAY_TZ', 'America/Argentina/Buenos_Aires'),

    /*
    | Zona horaria que se asume cuando el gateway manda una fecha sin zona
    | (por ejemplo "2026-10-04 14:32:10"). Si manda epoch (segundos o ms) no se usa.
    */
    'gateway_timezone' => env('TELEMETRY_GATEWAY_TZ', 'America/Argentina/Buenos_Aires'),

    /*
    | Broker MQTT al que se suscribe `php artisan telemetry:listen`.
    | Topics esperados: {prefix}/{serial_gateway}/telemetry | cip | status
    */
    'mqtt' => [
        'host' => env('MQTT_HOST', '127.0.0.1'),
        'port' => (int) env('MQTT_PORT', 1883),
        'client_id' => env('MQTT_CLIENT_ID', 'ivess-ingestor'),
        'username' => env('MQTT_USERNAME') ?: null,
        'password' => env('MQTT_PASSWORD') ?: null,
        'tls' => (bool) env('MQTT_TLS', false),
        'tls_ca_file' => env('MQTT_TLS_CA_FILE') ?: null,
        'topic_prefix' => env('MQTT_TOPIC_PREFIX', 'ivess'),
        'qos' => (int) env('MQTT_QOS', 1),
        // Sesión persistente: si el ingestor se cae, el broker le guarda los mensajes QoS 1.
        'clean_session' => filter_var(env('MQTT_CLEAN_SESSION', false), FILTER_VALIDATE_BOOL),
        'keep_alive' => (int) env('MQTT_KEEP_ALIVE', 30),
    ],

    /*
    | API REST de Exemys M2M (m2m.exemys.com). Basic Auth con un usuario del acceso web.
    | El unit_id es el ID interno de la plataforma (el combo "sitio" del portal), no el ID del GRD.
    */
    'exemys' => [
        'base_url' => env('EXEMYS_BASE_URL', 'https://m2m.exemys.com/api/v1'),
        'username' => env('EXEMYS_USERNAME', ''),
        'password' => env('EXEMYS_PASSWORD', ''),
        'unit_id' => (int) env('EXEMYS_UNIT_ID', 0),
        'timeout' => (int) env('EXEMYS_TIMEOUT', 20),
        // El servidor no envía el certificado intermedio y OpenSSL no lo descarga solo:
        // se usa un bundle propio con la cadena de Let's Encrypt (ISRG Root X1 -> Root YR -> YR2).
        'ca_bundle' => env('EXEMYS_CA_BUNDLE') ?: resource_path('certs/exemys-ca.pem'),

        // Planta que se alimenta de esta unidad (`php artisan exemys:sync` la crea si no existe).
        'plant_name' => env('EXEMYS_PLANT_NAME', 'Szykula Aguas Escobar S.A.'),
        'plant_location' => env('EXEMYS_PLANT_LOCATION', 'Escobar'),

        // Canal de Exemys (ioID) => key de la variable del panel. Los canales sin mapear se ignoran.
        'io_map' => [
            53292 => 'alkaline',    // AN1 · conductividad del agua (la plataforma ya la entrega en mS/cm)
            53294 => 'temperature', // AN2 · temperatura del agua (la plataforma ya la entrega en °C)
            53295 => 'chlorine',    // AN3 · presencia de cloro en ppm (mientras dé error de lectura, "Sin dato")
            53296 => 'peracetic',   // AN4 · ácido peracético en ppm (alarma por baja)
            53920 => 'disinfectant',    // AN5 · se guarda como ozono o dióxido según la planta (la plataforma ya lo entrega en ppm)
            53921 => 'effective_time',  // AN6 · tiempo efectivo de lavado (segundos)
        ],

        // Marcas CIP del PLC (1 = etapa corriendo, 0 = terminada): ioID => 'equipo.etapa'.
        // Canales I1–I8 del módulo = M800–M807 del PLC FATEK.
        'cip_map' => [
            53922 => 'lavadora.saneado',         // I1 · M800
            53923 => 'lavadora.enjuague',        // I2 · M801
            53924 => 'lavadora.desinfeccion',    // I3 · M802
            53925 => 'lavadora.enjuague_final',  // I4 · M803
            53926 => 'llenadora.saneado',        // I5 · M804
            53927 => 'llenadora.enjuague',       // I6 · M805
            53928 => 'llenadora.desinfeccion',   // I7 · M806
            53929 => 'llenadora.enjuague_final', // I8 · M807
        ],

        // Marca "proceso CIP pendiente" de cada equipo (ioID => equipo). Mientras está en 1 el ciclo
        // se sigue esperando; si baja a 0 sin terminar el enjuague final, se corta como incompleto.
        'cip_hold_map' => [
            53935 => 'lavadora',  // Modo CIP LAV
            53936 => 'llenadora', // Modo CIP LLEN
        ],

        // Equipo en producción (I9 e I10): con el equipo detenido sus variables no se registran.
        'production_map' => [
            53930 => 'lavadora',  // I9
            53931 => 'llenadora', // I10
        ],

        // Condiciones operativas de las celdas y del tanque (I13–I16), para la matriz de inhibición
        // (App\Services\Telemetry\InhibitionRules). 1 = normal (hay flujo / nivel correcto), 0 = inhibe.
        'signal_map' => [
            54453 => 'flow_chlorine_dioxide', // I13 · sensor de flujo dióxido
            54454 => 'flow_peracetic',        // I14 · sensor de flujo peracético
            54455 => 'flow_chlorine',         // I15 · sensor de flujo cloro
            54456 => 'level_hot_water',       // I16 · sensor de nivel tanque lavadora
        ],

        // Límites configurados en la web que se escriben en el módulo para que la pantalla local del
        // PLC pinte rojo / verde con los mismos valores: ioID => canal de escritura + qué valor.
        // Fuentes: key de variable (su setpoint / mínimo), "<key>_high" (máximo), "disinfectant" y
        // "disinfectant_high" (el desinfectante de la planta, ozono o dióxido) o "cip_period_days".
        // Las variables del módulo son enteras: "scale" multiplica el valor al escribirlo (dióxido, cloro y conductividad ×100: 0.15 → 15, 7 → 700; temperatura ×10: 60 → 600) y
        // divide lo que lee de vuelta; el PLC lo interpreta con la misma escala.
        'setpoint_out_map' => [
            55161 => ['channel' => 'an7', 'source' => 'disinfectant', 'scale' => 100],      // Dióxido mínimo (×100)
            55162 => ['channel' => 'an8', 'source' => 'disinfectant_high', 'scale' => 100], // Dióxido máximo (×100)
            55163 => ['channel' => 'an9', 'source' => 'temperature', 'scale' => 10],       // Temperatura mínima (×10)
            55164 => ['channel' => 'an10', 'source' => 'alkaline', 'scale' => 100],        // Conductividad mínima (×100)
            55165 => ['channel' => 'an11', 'source' => 'peracetic'],        // Peracético mínimo
            55166 => ['channel' => 'an12', 'source' => 'cip_period_days'],  // Periodicidad CIP (días)
            55178 => ['channel' => 'an13', 'source' => 'chlorine', 'scale' => 100],        // Cloro en enjuague mínimo (×100)
        ],

        // Escribir esos límites en el módulo (en cada exemys:sync, solo los que difieren). Apagado
        // hasta probarlo con el módulo en línea: `php artisan exemys:setpoints` muestra la comparación.
        'write_setpoints' => filter_var(env('EXEMYS_WRITE_SETPOINTS', false), FILTER_VALIDATE_BOOL),

        // Mientras el módulo no lee los equipos: el scheduler simula la planta (`telemetry:simulate --exemys`) en lugar de sincronizar.
        'simulate' => filter_var(env('EXEMYS_SIMULATE', false), FILTER_VALIDATE_BOOL),

        // Desde esta fecha (hora Argentina) la plataforma entrega los valores convertidos: lo anterior no se importa.
        'data_from' => env('EXEMYS_DATA_FROM', '2026-11-04 19:00:00'),

        // Días de histórico a traer la primera vez (después solo trae lo nuevo).
        'backfill_days' => (int) env('EXEMYS_BACKFILL_DAYS', 30),
    ],

    'retention' => [
        'raw_days' => (int) env('TELEMETRY_RAW_DAYS', 120),     // lecturas crudas
        'hourly_days' => (int) env('TELEMETRY_HOURLY_DAYS', 800), // promedios horarios
        'inbox_days' => (int) env('TELEMETRY_INBOX_DAYS', 30),  // mensajes MQTT crudos
        'events_months' => (int) env('TELEMETRY_EVENTS_MONTHS', 12), // eventos de alarma (se guardan y se muestran)
        'cip_months' => (int) env('TELEMETRY_CIP_MONTHS', 12),     // historial de saneados (ciclos CIP cerrados)
    ],

    'cip' => [
        // Estado de la planta cuando un CIP está vencido: 'alarma' (rojo) o 'atencion' (amarillo).
        'expired_plant_status' => env('TELEMETRY_CIP_EXPIRED_STATUS', 'alarma'),
        // Si un equipo nunca informó un CIP, ¿pone la planta en atención?
        'missing_is_attention' => filter_var(env('TELEMETRY_CIP_MISSING_ATTENTION', false), FILTER_VALIDATE_BOOL),
        // Un ciclo armado desde las marcas del PLC sin ninguna etapa activa durante estos minutos se cierra
        // incompleto. 0 = nunca: el ciclo queda pendiente hasta que termine o arranque otro saneado.
        'stale_minutes' => (int) env('TELEMETRY_CIP_STALE_MINUTES', 0),
    ],

    'panel' => [
        'chart_days' => 30,
        'cip_history_months' => 13,
        'poll_seconds' => (int) env('TELEMETRY_POLL_SECONDS', 30),
    ],

    // Token del instalador web /instalar (dejarlo vacío una vez instalado).
    'install_token' => (string) env('INSTALL_TOKEN', ''),


    // Tolerancia para relojes de gateway adelantados: más allá de esto se usa la hora de llegada.
    'max_future_skew_seconds' => 300,
];
