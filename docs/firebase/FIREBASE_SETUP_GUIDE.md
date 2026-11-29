# Firebase Project Setup Guide

1. **Create Firebase Projects:** Create separate `dev` and `prod` projects in Firebase Console. Enable **Authentication (Google)**, **Cloud Firestore**, and **Cloud Storage**.
2. **Provision Server-Only Service Account:**
   - Generate a Service Account JSON key in Firebase Project Settings -> Service Accounts.
   - Save it **only** on the Windows Server at `storage/app/private/firebase-service-account.json`.
   - Never copy this file to Electron client PCs or commit it to Git.
3. **Configure `.env` on the Windows Server:**
   - Copy keys from `.env.example`: `FIREBASE_ENV`, `FIREBASE_PROJECT_ID`, `FIREBASE_API_KEY`, `FIREBASE_AUTH_DOMAIN`, `FIREBASE_STORAGE_BUCKET`, `FIREBASE_CREDENTIALS`, `PHARMACY_UUID`, `BRANCH_UUID`.
   - Keep `FIREBASE_AUTH_ENABLED=false`, `FIREBASE_FIRESTORE_ENABLED=false`, `FIREBASE_STORAGE_ENABLED=false` until ready to enable.
4. **Deploy Rules & Indexes:**
   - `firebase deploy --only firestore:rules,firestore:indexes,storage`
5. **Account Linking & Recovery:**
   - Staff always log in locally via email/password offline.
   - Optional Google Sign-In maps a verified Firebase `sub` (`firebase_uid`) to an existing local user (`users.uuid`) via `FirebaseIdentityService` without altering local roles or passwords.

