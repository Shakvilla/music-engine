package beatzclik.offline

fun isAvailableOffline(downloadFinished: Boolean, localAudioOpens: Boolean): Boolean {
    return downloadFinished && localAudioOpens
}
