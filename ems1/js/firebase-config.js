// js/firebase-config.js
// Shared Firebase configuration for all pages

import { initializeApp } from "https://www.gstatic.com/firebasejs/10.0.0/firebase-app.js";
import { getDatabase }   from "https://www.gstatic.com/firebasejs/10.0.0/firebase-database.js";

export const firebaseConfig = {
  apiKey:            "AIzaSyDMnOZimurF5d3v5w8mCpuOw3mftlkowTg",
  authDomain:        "disag-ams.firebaseapp.com",
  databaseURL:       "https://disag-ams-default-rtdb.asia-southeast1.firebasedatabase.app",
  projectId:         "disag-ams",
  storageBucket:     "disag-ams.firebasestorage.app",
  messagingSenderId: "376768408779",
  appId:             "1:376768408779:web:0bbf04a89801d47148ff4e"
};

const app = initializeApp(firebaseConfig);
export const db = getDatabase(app);
