package beatzclik.offline

import kotlin.test.Test
import kotlin.test.assertFalse
import kotlin.test.assertTrue

class OfflineAvailabilityTest {
    @Test
    fun completedDownloadWithReadableAudioIsAvailable() {
        assertTrue(isAvailableOffline(downloadFinished = true, localAudioOpens = true))
    }

    @Test
    fun unfinishedDownloadIsUnavailableEvenIfPartialAudioOpens() {
        assertFalse(isAvailableOffline(downloadFinished = false, localAudioOpens = true))
    }

    @Test
    fun completedDownloadWithUnreadableAudioIsUnavailable() {
        assertFalse(isAvailableOffline(downloadFinished = true, localAudioOpens = false))
    }
}
