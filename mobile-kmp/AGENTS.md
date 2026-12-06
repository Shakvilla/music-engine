# BeatzClik mobile team

Open this directory as the mobile workspace. For this rebuild the user is product owner and a contributing developer. The coordinator convenes the specialists below as the work calls for them and integrates their findings. Give each change one editor and have another role review it. Keep the legacy app available as a read-only reference.

| Stage | Lead and handoff | User participation |
|---|---|---|
| Discovery | Product and API lead uses musicengine-discovery to turn a listener journey into examples and a backend contract. | Choose the listener, scope, and expected behavior. |
| Design | KMP mentor uses musicengine-kmp-pairing to sketch the shared and native responsibilities, screen states, and one alternative. | Walk through a track from tap to audio and choose the design. |
| Implementation | Mentor pairs with the user on a small change. Coordinator can handle agreed setup and integration. | Choose a function or test to write. Review each feature diff together before starting the next slice. |
| Verification | Quality and release lead uses musicengine-mobile-release. Send reproducible failures to the author with expected and observed results. | Run a device scenario and interpret the results together. |
| Deployment and maintenance | Release lead prepares beta evidence, rollout criteria, and recovery options. Coordinator returns issues to discovery. | Decide when to distribute beta and production builds, then review first-release health. |

At handoff record the decision, evidence, unresolved question, and next owner in the feature issue or current chat. Carry the learner's selected exercise forward. Ask about Kotlin experience at kickoff and adjust the amount of scaffolding. Store publication requires the user's explicit instruction.

## First workshop

The first internal Android and iPhone builds must support online album playback and offline listening. While online, save an eligible song. Enable airplane mode with Wi-Fi off, close and reopen the app, find the song in the library, and play it through screen lock. Playback must work from the completed local file. An interrupted download stays unavailable offline until a retry succeeds. At the final track with repeat off, disable Next and preserve playback position. With Repeat All, Next returns to the first track. The first suggested coding exercise is a shared queue test and transition. Verify login and track responses locally before defining the network model. UI toolkit, app identifiers, and launch scope are open decisions.
