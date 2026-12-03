{{-- Lógica compartida de "Programar auditoría" y "Poner fecha / Reprogramar": cuánto falta para la
     fecha elegida (con el reloj de México del servidor) y la confirmación cuando es con menos de las
     horas mínimas (config auditorias.horas_minimas_aviso). Se mezcla en el x-data de la ventana:
         x-data="{ ...auditScheduling(), fecha: '', hora: '', enviando: false, ... }"
     y usa sus "fecha", "hora", "enviando" y $refs.formulario. Son métodos (no getters) porque el
     spread de un objeto evalúa los getters una sola vez. --}}
@once
<script>
    window.auditScheduling = () => ({
        ahoraServidor: @js(\App\Models\Audit::localNow()->format('Y-m-d\TH:i:s')),
        cargado: Date.now(),
        minHoras: @js(\App\Models\Audit::minNoticeHours()),
        confirmando: false,
        confirmado: false,

        // Horas que faltan para la fecha elegida (null sin fecha u hora).
        horasFaltan() {
            if (! this.fecha || ! this.hora) return null;
            const elegida = new Date(this.fecha + 'T' + String(this.hora).slice(0, 5) + ':00');
            return (elegida - new Date(this.ahoraServidor) - (Date.now() - this.cargado)) / 36e5;
        },
        pocaAnticipacion() {
            const h = this.horasFaltan();
            return h !== null && h > 0 && h < this.minHoras;
        },
        faltanTexto() {
            const h = this.horasFaltan();
            if (h === null || h <= 0) return '';
            if (h < 1) return 'en menos de 1 hora';
            const horas = Math.floor(h);
            return 'en ' + horas + (horas === 1 ? ' hora' : ' horas');
        },
        fechaTexto() {
            if (! this.fecha || ! this.hora) return '';
            return new Date(this.fecha + 'T' + String(this.hora).slice(0, 5) + ':00')
                .toLocaleString('es-MX', { weekday: 'long', day: 'numeric', month: 'long', hour: 'numeric', minute: '2-digit' });
        },

        // Envío del formulario: con poca anticipación primero se pide confirmar.
        enviar(e) {
            if (this.enviando) { e.preventDefault(); return; }
            if (this.pocaAnticipacion() && ! this.confirmado) {
                e.preventDefault();
                this.confirmando = true;
                return;
            }
            this.enviando = true;
        },
        confirmar() {
            this.confirmado = true;
            this.confirmando = false;
            this.$nextTick(() => this.$refs.formulario.requestSubmit());
        },
    });
</script>
@endonce
