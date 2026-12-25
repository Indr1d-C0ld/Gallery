package io.github.indr1dc0ld.gallery

import android.Manifest
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.content.pm.ServiceInfo
import android.graphics.BitmapFactory
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import androidx.work.BackoffPolicy
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.ForegroundInfo
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.OutOfQuotaPolicy
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import java.io.File
import java.util.concurrent.TimeUnit

/**
 * Manda le foto in coda, una per volta. Lo fa partire WorkManager quando c'e' rete, anche ad app
 * chiusa: se la rete cade il lavoro si ferma e riprende da solo.
 */
class Invio(private val ctx: Context, p: WorkerParameters) : CoroutineWorker(ctx, p) {

    override suspend fun getForegroundInfo(): ForegroundInfo {   // prima di Android 12
        val n = avviso(ctx, INCORSO).setContentTitle("Carico le foto in Gallery").setOngoing(true).setProgress(0, 0, true).build()
        return if (Build.VERSION.SDK_INT >= 29) ForegroundInfo(ID_INCORSO, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC) else ForegroundInfo(ID_INCORSO, n)
    }

    override suspend fun doWork(): Result = uno.withLock {
        withContext(Dispatchers.IO) {
            try {
                while (true) {
                    val v = Coda.prossima(ctx) ?: break
                    if (!manda(v)) return@withContext Result.retry()
                }
                Result.success()
            } finally {
                NotificationManagerCompat.from(ctx).cancel(ID_INCORSO)
                racconta(ctx)
            }
        }
    }

    /** False: da riprovare piu' tardi, le altre aspettano con lei. */
    private suspend fun manda(v: Voce): Boolean {
        val token = Segreti.token(ctx)
        if (token == null) { fermaTutte("Il telefono non è collegato a Gallery."); return true }
        Coda.avanzamento.value = 0f
        Coda.segna(ctx, v.id) { it.copy(stato = Stato.INVIO, messaggio = "") }
        inCorso(v)
        val appoggio = File(ctx.cacheDir, "${v.id}.invio")
        try {
            val i = Preferenze.info(ctx)
            val originale = Coda.originale(ctx, v.id)
            if (!originale.exists()) throw ApiErrore(422, "La foto non è più sul telefono.")
            val (file, tipo) = Immagini.pronta(originale, appoggio, i?.byteMax ?: (20L * 1024 * 1024), i?.pixelMax ?: 40_000_000L)
            val r = Api.carica(Preferenze.server(ctx), token, file, tipo, v) { Coda.avanzamento.value = it }
            Coda.segna(ctx, v.id) { it.copy(stato = Stato.FATTA, url = r.str("url"), privata = r.optBoolean("private"), doppione = r.optBoolean("duplicate"),
                senzaPosizione = r.optBoolean("location_removed"), titolo = r.str("title", it.titolo), album = r.str("folder", it.album)) }
            originale.delete()
            return true
        } catch (e: CancellationException) {
            Coda.segna(ctx, v.id) { if (it.stato == Stato.INVIO) it.copy(stato = Stato.ATTESA) else it }
            throw e
        } catch (e: ApiErrore) {
            if (e.riprovabile && (e.http == 0 || v.tentativi < 8)) {
                Coda.segna(ctx, v.id) { it.copy(stato = Stato.ATTESA, messaggio = e.message!!, tentativi = it.tentativi + if (e.http == 0) 0 else 1) }
                return false
            }
            if (e.http == 401 || e.http == 503) fermaTutte(e.message!!)   // token revocato, scaduto o API spenta: vale per tutte
            else Coda.segna(ctx, v.id) { it.copy(stato = Stato.ERRORE, messaggio = e.message!!) }
            return true
        } finally { appoggio.delete() }
    }

    private fun fermaTutte(perche: String) = Coda.segnaTutte(ctx) {
        if (it.stato == Stato.ATTESA || it.stato == Stato.INVIO) it.copy(stato = Stato.ERRORE, messaggio = perche) else it
    }

    private fun inCorso(v: Voce) {
        if (MainActivity.inPrimoPiano) return
        val restano = Coda.voci.value.count { it.stato == Stato.ATTESA }
        mostra(ctx, ID_INCORSO, avviso(ctx, INCORSO).setContentTitle("Carico in Gallery").setOngoing(true).setProgress(0, 0, true)
            .setContentText(v.titolo.ifEmpty { "Una foto" } + if (restano > 0) quante(restano, ", poi un'altra", ", poi altre #") else "").build())
    }

    companion object {
        private const val LAVORO = "invio"
        private const val INCORSO = "incorso"
        private const val ESITI = "esiti"
        private const val ID_INCORSO = 1
        private const val ID_ESITO = 2
        private val uno = Mutex()

        /** [subito]: non aspettare il prossimo tentativo programmato. */
        fun programma(ctx: Context, subito: Boolean = true) {
            val inCorso = Coda.voci.value.any { it.stato == Stato.INVIO }
            val r = OneTimeWorkRequestBuilder<Invio>()
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .setBackoffCriteria(BackoffPolicy.LINEAR, 30, TimeUnit.SECONDS)
                .setExpedited(OutOfQuotaPolicy.RUN_AS_NON_EXPEDITED_WORK_REQUEST).build()
            WorkManager.getInstance(ctx).enqueueUniqueWork(LAVORO, when {
                !subito -> ExistingWorkPolicy.KEEP
                inCorso -> ExistingWorkPolicy.APPEND_OR_REPLACE
                else -> ExistingWorkPolicy.REPLACE
            }, r)
        }

        fun ferma(ctx: Context) {
            WorkManager.getInstance(ctx).cancelUniqueWork(LAVORO)
            NotificationManagerCompat.from(ctx).cancelAll()
        }

        fun canali(ctx: Context) = ctx.getSystemService(NotificationManager::class.java).createNotificationChannels(listOf(
            NotificationChannel(INCORSO, "Caricamento in corso", NotificationManager.IMPORTANCE_LOW),
            NotificationChannel(ESITI, "Foto caricate", NotificationManager.IMPORTANCE_DEFAULT)))

        private fun avviso(ctx: Context, canale: String) = NotificationCompat.Builder(ctx, canale)
            .setSmallIcon(R.drawable.ic_notifica).setColor(0xFFB03325.toInt()).setOnlyAlertOnce(true)
            .setContentIntent(PendingIntent.getActivity(ctx, 0, Intent(ctx, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK), PendingIntent.FLAG_IMMUTABLE))

        private fun mostra(ctx: Context, id: Int, n: Notification) {
            if (Build.VERSION.SDK_INT >= 33 && ContextCompat.checkSelfPermission(ctx, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) return
            NotificationManagerCompat.from(ctx).notify(id, n)
        }

        /** L'esito di cio' che e' finito mentre l'app non era davanti: una notifica sola, con il link pronto. */
        private fun racconta(ctx: Context) {
            val nuove = Coda.voci.value.filter { !it.annunciata && (it.stato == Stato.FATTA || it.stato == Stato.ERRORE) }
            if (nuove.isEmpty()) return
            val ids = nuove.map { it.id }.toSet()
            Coda.segnaTutte(ctx) { if (it.id in ids) it.copy(annunciata = true) else it }
            if (MainActivity.inPrimoPiano) return
            val fatte = nuove.filter { it.stato == Stato.FATTA }; val male = nuove.size - fatte.size
            val link = fatte.filter { it.url.isNotEmpty() && !it.privata }.joinToString("\n") { it.url }
            val b = avviso(ctx, ESITI).setAutoCancel(true)
                .setContentTitle(if (fatte.isEmpty()) quante(male, "Una foto non è stata caricata", "# foto non sono state caricate") else quante(fatte.size, "Foto caricata in Gallery", "# foto caricate in Gallery"))
                .setContentText(when {
                    male > 0 && fatte.isNotEmpty() -> quante(male, "Una non è riuscita: tocca per vedere", "# non sono riuscite: tocca per vedere")
                    male > 0 -> nuove.first().messaggio
                    fatte.size == 1 && fatte[0].privata -> "Privata: si vede solo dal pannello"
                    fatte.size == 1 -> fatte[0].titolo.ifEmpty { fatte[0].url }
                    else -> fatte.map { it.album }.distinct().singleOrNull()?.takeIf { it.isNotEmpty() }?.let { "Album $it" } ?: "Tocca per vederle"
                })
            if (fatte.size == 1) BitmapFactory.decodeFile(Coda.provino(ctx, fatte[0].id).path)?.let { b.setLargeIcon(it) }
            if (link.isNotEmpty()) {
                val uso = PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
                b.addAction(0, if (fatte.size == 1) "Copia il link" else "Copia i link", PendingIntent.getBroadcast(ctx, 1, Intent(ctx, CopiaLink::class.java).putExtra("link", link), uso))
                b.addAction(0, "Condividi", PendingIntent.getActivity(ctx, 2, condividi(link), uso))
            }
            mostra(ctx, ID_ESITO, b.build())
        }
    }
}

/** «Copia il link» dalla notifica. Non e' raggiungibile dalle altre app. */
class CopiaLink : BroadcastReceiver() {
    override fun onReceive(ctx: Context, i: Intent) {
        i.getStringExtra("link")?.let { copia(ctx, it) }
        NotificationManagerCompat.from(ctx).cancel(2)
    }
}
