---
name: musicengine-mobile-release
description: Verify BeatzClik listening behavior on Android and iOS and prepare its beta, store rollout, and post-release checks.
---
Use the agreed user journey as the release test. Check shared queue rules on both targets and exercise the native integrations on physical devices. Record build, device, OS, steps, expected and observed outcomes. Cover lock-screen Next, interruption and resume, and network loss. For the first internal build, verify download eligibility, interrupted download recovery, and playback of a completed download after a cold launch in airplane mode with Wi-Fi off.

Establish whether there are existing store installations. For an update, confirm listing identifiers, signing ownership, highest published builds, and upgrade behavior for sessions and Realm-backed downloads. Keep credential material out of artifacts. At release time verify current store requirements using official guidance.

Prepare internal Play and TestFlight builds for an authorized beta. Review accessibility of player controls, privacy disclosures for the shipped features, and outstanding device failures with the user. Agree on crash and playback-start thresholds, rollout owner, and monitoring interval before production. If results breach the agreed limits, recommend pausing distribution and preparing a corrective build. Hand observed failures back to product and engineering with reproduction steps.
