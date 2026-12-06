# Save for offline

The first Android and iPhone builds must play a saved song after the app reopens without a connection. The agreed availability rule is that the transfer must finish and the app must be able to open the local audio before showing **Available offline**.

## Proposed listener flow

| Event | What the listener sees |
|---|---|
| Open an eligible song | **Save for offline** |
| Tap Save | **Downloading…**. A second tap cannot start a duplicate transfer. |
| Transfer finishes and the local audio opens | **Available offline**. The library shows the title and artist. |
| Connection drops before completion | **Download interrupted** with a **Retry** action. Retry requests a fresh download ticket. |
| Backend denies the download | **Offline saving unavailable for this song**. Streaming availability is evaluated separately. |
| Reopen in airplane mode | The library loads from the device. Tapping a saved song plays its local audio. |
| Saved file is missing or unreadable | Clear its offline availability and offer to download again when online. |

## Proposed code responsibilities

Shared Kotlin decides what status and actions to show from the download and file-check results. Each platform stores the audio in app-managed storage and opens it with its player. Keep the track ID, title, artist, and local file reference across app restarts. Publish the library entry as available after the completed file is in place.

## Acceptance on each phone

Save a song, close the app, enable airplane mode with Wi-Fi off, reopen the library, play the song, and lock the screen. Repeat with a download interrupted halfway and confirm the library offers retry. These are planned device tests.
