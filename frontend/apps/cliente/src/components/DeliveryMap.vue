<script setup>
import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'

// Mapa da entrega (Leaflet + OpenStreetMap, sem chave de API — mesmo mapa do
// CheckAutomate). O ponto vem do GPS do celular ("Enviar minha localização",
// que pede a permissão do Android/iPhone) ou de um toque/arraste no mapa.
// O ponto vai para o entregador; com zonas, também define a taxa.
var props = defineProps({
  store: { type: Object, default: null },        // { lat, lng } — loja, se marcada
  zones: { type: Object, default: null },        // { free_km, max_km }
  modelValue: { type: Object, default: null },   // { lat, lng, source: 'gps'|'mapa', accuracy }
  autoLocate: { type: Boolean, default: false }, // pede a localização ao abrir
})
var emit = defineEmits(['update:modelValue'])

var DEFAULT_CENTER = [-1.4558, -48.4902] // Belém/PA (mesmo padrão do admin)
var GOOD_ACCURACY_M = 25                  // para de refinar quando chega aqui
var WEAK_ACCURACY_M = 100                 // acima disso, pede para conferir o pino
var LOCATE_TIMEOUT_MS = 15000

var mapEl = ref(null)
var locating = ref(false)
var geoError = ref('')
var geoHelp = ref('')
var map = null
var pin = null
var accuracyCircle = null
var watchId = null
var stopTimer = null

var ua = typeof navigator !== 'undefined' ? navigator.userAgent : ''
var isIOS = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && typeof document !== 'undefined' && 'ontouchend' in document)
var isAndroid = /Android/.test(ua)

// Ícones em HTML: os PNG padrão do Leaflet se perdem no build do Vite.
var storeIcon = L.divIcon({ className: 'dm-icon', html: '<span class="dm-store">🏪</span>', iconSize: [34, 34], iconAnchor: [17, 17] })
var pinIcon = L.divIcon({ className: 'dm-icon', html: '<span class="dm-pin">📍</span>', iconSize: [36, 36], iconAnchor: [18, 34] })

var status = computed(function() {
  var p = props.modelValue
  if (!p) return null
  if (p.source === 'gps') {
    var acc = p.accuracy != null ? formatMeters(p.accuracy) : null
    if (p.accuracy != null && p.accuracy > WEAK_ACCURACY_M) {
      return { kind: 'weak', text: 'Precisão baixa' + (acc ? ' (~' + acc + ')' : '') + '. Arraste o 📍 até a porta certa.' }
    }
    return { kind: 'ok', text: 'Localização do celular recebida' + (acc ? ' · precisão de ~' + acc : '') }
  }
  return { kind: 'ok', text: 'Ponto marcado no mapa' }
})

onMounted(function() {
  var center = props.modelValue ? [props.modelValue.lat, props.modelValue.lng]
    : props.store ? [props.store.lat, props.store.lng]
    : DEFAULT_CENTER
  map = L.map(mapEl.value, { zoomControl: true }).setView(center, props.modelValue || props.store ? 14 : 12)
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '© OpenStreetMap',
  }).addTo(map)

  if (props.store) {
    L.marker([props.store.lat, props.store.lng], { icon: storeIcon, interactive: false }).addTo(map)
  }

  if (props.store && props.zones) {
    var radius = L.circle([props.store.lat, props.store.lng], {
      radius: props.zones.max_km * 1000, color: '#DD6F2D', weight: 2, dashArray: '6 6', fillOpacity: 0.06, interactive: false,
    }).addTo(map)
    if (props.zones.free_km > 0) {
      L.circle([props.store.lat, props.store.lng], {
        radius: props.zones.free_km * 1000, color: '#2E7D32', weight: 2, fillOpacity: 0.08, interactive: false,
      }).addTo(map)
    }
    if (!props.modelValue) map.fitBounds(radius.getBounds(), { padding: [10, 10] })
  }

  if (props.modelValue) {
    placePin(props.modelValue, true)
    showAccuracy(props.modelValue)
  }

  map.on('click', function(e) { setPoint(e.latlng) })
  setTimeout(function() { map && map.invalidateSize() }, 250)

  if (props.autoLocate && !props.modelValue) useMyLocation()
})

onUnmounted(function() {
  stopWatch()
  if (map) map.remove()
  map = null
})

watch(() => props.modelValue, function(v) {
  if (v && pin) {
    var cur = pin.getLatLng()
    if (cur.lat !== v.lat || cur.lng !== v.lng) pin.setLatLng([v.lat, v.lng])
  }
})

function formatMeters(m) {
  if (m >= 1000) return (m / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + ' km'
  return Math.round(m) + ' m'
}

function placePin(p, center) {
  if (!map) return
  if (!pin) {
    pin = L.marker([p.lat, p.lng], { icon: pinIcon, draggable: true }).addTo(map)
    pin.on('dragend', function() { setPoint(pin.getLatLng()) })
  } else {
    pin.setLatLng([p.lat, p.lng])
  }
  if (center) map.setView([p.lat, p.lng], Math.max(map.getZoom(), 17))
}

// Círculo azul = margem de erro informada pelo aparelho.
function showAccuracy(p) {
  if (!map) return
  if (accuracyCircle) {
    accuracyCircle.remove()
    accuracyCircle = null
  }
  if (p.source === 'gps' && p.accuracy) {
    accuracyCircle = L.circle([p.lat, p.lng], {
      radius: p.accuracy, color: '#1E88E5', weight: 1, fillOpacity: 0.12, interactive: false,
    }).addTo(map)
  }
}

// Toque/arraste: o cliente ajustou à mão — vale o ponto, sem margem de erro.
function setPoint(ll) {
  stopWatch()
  var p = { lat: Number(ll.lat.toFixed(6)), lng: Number(ll.lng.toFixed(6)), source: 'mapa', accuracy: null }
  placePin(p, false)
  showAccuracy(p)
  geoError.value = ''
  geoHelp.value = ''
  emit('update:modelValue', p)
}

function stopWatch() {
  if (watchId !== null && navigator.geolocation) navigator.geolocation.clearWatch(watchId)
  watchId = null
  clearTimeout(stopTimer)
  locating.value = false
}

// Pede a localização ao aparelho (o Android/iPhone mostra a permissão) e
// refina por alguns segundos: a primeira leitura costuma ser a da rede; o
// GPS chega logo depois, mais preciso.
function useMyLocation() {
  geoError.value = ''
  geoHelp.value = ''
  if (!navigator.geolocation || !window.isSecureContext) {
    geoError.value = 'Este navegador não informa a localização. Toque no mapa para marcar o ponto.'
    return
  }
  stopWatch()
  locating.value = true
  var best = null

  watchId = navigator.geolocation.watchPosition(function(pos) {
    var acc = Math.round(pos.coords.accuracy || 0)
    if (best && acc >= best.accuracy) return
    best = {
      lat: Number(pos.coords.latitude.toFixed(6)),
      lng: Number(pos.coords.longitude.toFixed(6)),
      source: 'gps',
      accuracy: acc,
    }
    placePin(best, true)
    showAccuracy(best)
    emit('update:modelValue', best)
    if (acc <= GOOD_ACCURACY_M) stopWatch()
  }, function(err) {
    if (best) { stopWatch(); return } // já tem um ponto: fica com ele
    stopWatch()
    explainError(err)
  }, { enableHighAccuracy: true, timeout: LOCATE_TIMEOUT_MS, maximumAge: 0 })

  stopTimer = setTimeout(function() {
    var gotIt = !!best
    stopWatch()
    if (!gotIt) explainError({ code: 3 })
  }, LOCATE_TIMEOUT_MS + 1000)
}

function explainError(err) {
  if (err.code === 1) {
    geoError.value = 'A localização está bloqueada para o PagFood.'
    geoHelp.value = isIOS
      ? 'No iPhone: Ajustes → Privacidade e Segurança → Serviços de Localização → ative; em “Sites do Safari” (ou no seu navegador) escolha “Ao Usar o App” e ligue “Localização Precisa”. Depois toque em “Enviar minha localização” de novo.'
      : isAndroid
        ? 'No Android: toque no cadeado ao lado do endereço do site → Permissões → Localização → Permitir. Confira também se a localização do celular está ligada. Depois toque em “Enviar minha localização” de novo.'
        : 'Libere a localização para este site nas configurações do navegador e tente de novo.'
  } else if (err.code === 2) {
    geoError.value = 'Não deu para achar sua posição. Ligue a localização (GPS) do celular e tente de novo.'
  } else {
    geoError.value = 'O GPS demorou para responder. Tente de novo perto de uma janela ou marque no mapa.'
  }
}

defineExpose({ useMyLocation })
</script>

<template>
  <div class="dm">
    <button type="button" class="dm-locate" :disabled="locating" @click="useMyLocation">
      <template v-if="locating">{{ modelValue?.source === 'gps' ? 'Melhorando a precisão...' : 'Buscando sua localização...' }}</template>
      <template v-else>📍 {{ modelValue?.source === 'gps' ? 'Atualizar minha localização' : 'Enviar minha localização' }}</template>
    </button>
    <div v-if="status" class="dm-status" :class="'dm-status--' + status.kind">{{ status.kind === 'ok' ? '✓ ' : '⚠ ' }}{{ status.text }}</div>
    <p v-if="geoError" class="dm-error">{{ geoError }}</p>
    <p v-if="geoHelp" class="dm-help">{{ geoHelp }}</p>
    <div ref="mapEl" class="dm-map"></div>
    <p class="dm-hint">O entregador recebe este ponto. Se precisar, toque no mapa ou arraste o 📍 até a porta.</p>
    <div v-if="zones" class="dm-legend">
      <span v-if="zones.free_km > 0"><i class="dm-dot dm-dot--free"></i> Grátis até {{ zones.free_km }} km</span>
      <span><i class="dm-dot dm-dot--max"></i> Entregamos até {{ zones.max_km }} km</span>
    </div>
  </div>
</template>

<style scoped>
.dm-locate {
  width: 100%;
  padding: 12px;
  margin-bottom: 10px;
  border: 1.5px solid var(--brand-accent);
  background: var(--brand-accent-soft);
  color: var(--c-orange-900);
  border-radius: var(--radius);
  font-family: var(--font-base);
  font-size: var(--fs-md);
  font-weight: var(--fw-bold);
  cursor: pointer;
}
.dm-locate:disabled { opacity: 0.6; }
.dm-status {
  padding: 8px 12px;
  margin-bottom: 10px;
  border-radius: var(--radius-sm);
  font-size: var(--fs-sm);
  font-weight: var(--fw-semibold);
}
.dm-status--ok { background: var(--status-ready-bg); color: var(--status-ready-color); }
.dm-status--weak { background: var(--status-pending-bg); color: var(--status-danger-color); }
.dm-map {
  height: 260px;
  border-radius: var(--radius);
  border: 1px solid var(--border-default);
  overflow: hidden;
  z-index: 0;
}
.dm-hint { font-size: var(--fs-xs); color: var(--text-muted); margin-top: 6px; }
.dm-error { font-size: var(--fs-sm); color: var(--status-danger-color); font-weight: var(--fw-semibold); margin: 0 0 6px; }
.dm-help {
  font-size: var(--fs-xs);
  color: var(--text-secondary);
  background: var(--surface-sunken);
  border-radius: var(--radius-sm);
  padding: 8px 10px;
  margin: 0 0 10px;
  line-height: 1.45;
}
.dm-legend {
  display: flex;
  gap: 14px;
  flex-wrap: wrap;
  font-size: var(--fs-xs);
  color: var(--text-secondary);
  margin-top: 6px;
}
.dm-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; vertical-align: middle; margin-right: 4px; }
.dm-dot--free { background: #2E7D32; }
.dm-dot--max { background: #DD6F2D; }
:deep(.dm-icon) { background: none; border: none; }
:deep(.dm-store), :deep(.dm-pin) { font-size: 28px; line-height: 1; display: block; filter: drop-shadow(0 1px 2px rgba(0,0,0,.35)); }
</style>
