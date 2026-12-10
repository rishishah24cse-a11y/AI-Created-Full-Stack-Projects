window.NexusVoice = (function () {
  const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition || null;
  let recognition = null;
  let isListening = false;
  let lastRecognizedText = '';
  let lastConfidence = null;

  function isSupported() {
    return Boolean(SpeechRecognition);
  }

  function speak(text) {
    const ttsEnabled = document.getElementById('voice-tts-toggle')?.checked;
    if (!ttsEnabled || !('speechSynthesis' in window) || !text) return;
    try {
      window.speechSynthesis.cancel();
      const utter = new SpeechSynthesisUtterance(text);
      utter.lang = document.getElementById('voice-lang')?.value || 'en-IN';
      utter.rate = 1.02;
      window.speechSynthesis.speak(utter);
    } catch (_) {}
  }

  function setTranscriptUI(statusLabel, badgeClass, text, showRunBtn = false) {
    const bar = document.getElementById('voice-transcript-bar');
    const badge = document.getElementById('voice-status-badge');
    const txt = document.getElementById('voice-transcript-text');
    const runBtn = document.getElementById('btn-voice-exec-now');
    bar.classList.remove('hidden');
    badge.className = `badge ${badgeClass}`;
    badge.textContent = statusLabel;
    txt.textContent = text;
    if (showRunBtn) {
      runBtn.classList.remove('hidden');
    } else {
      runBtn.classList.add('hidden');
    }
  }

  function updateMicButton(listening) {
    const btn = document.getElementById('btn-voice-toggle');
    if (!btn) return;
    if (listening) {
      btn.classList.add('listening');
      btn.textContent = 'Mic: Listening...';
    } else {
      btn.classList.remove('listening');
      btn.textContent = 'Mic: Off';
    }
  }

  function start() {
    if (!isSupported()) {
      setTranscriptUI('Unsupported Browser', 'badge-red', 'Web Speech API is not supported in this browser. Use Chromium/Edge or type commands in the console.');
      return;
    }
    if (isListening) {
      stop();
      return;
    }

    recognition = new SpeechRecognition();
    recognition.lang = document.getElementById('voice-lang')?.value || 'en-IN';
    recognition.interimResults = true;
    recognition.continuous = false;
    recognition.maxAlternatives = 1;

    recognition.onstart = () => {
      isListening = true;
      updateMicButton(true);
      setTranscriptUI('Listening (' + recognition.lang + ')', 'badge-red', 'Speak your emergency command clearly...');
    };

    recognition.onresult = (event) => {
      let interim = '';
      let finalTxt = '';
      let conf = null;
      for (let i = event.resultIndex; i < event.results.length; i++) {
        const res = event.results[i];
        if (res.isFinal) {
          finalTxt += res[0].transcript;
          conf = typeof res[0].confidence === 'number' ? res[0].confidence : null;
        } else {
          interim += res[0].transcript;
        }
      }

      if (interim) {
        setTranscriptUI('Transcribing...', 'badge-amber', interim);
      }

      if (finalTxt.trim() !== '') {
        lastRecognizedText = finalTxt.trim();
        lastConfidence = conf;
        const confStr = conf !== null ? ` [Confidence: ${Math.round(conf * 100)}%]` : '';
        document.getElementById('command-input').value = lastRecognizedText;
        setTranscriptUI('Recognized' + confStr, 'badge-green', lastRecognizedText, true);
        speak('Recognized command: ' + lastRecognizedText);
        // Submit to the exact same unified execution engine (sensitive writes still require manual confirmation!)
        if (window.NexusApp && typeof window.NexusApp.executeCommand === 'function') {
          window.NexusApp.executeCommand(lastRecognizedText, 'voice', lastConfidence);
        }
      }
    };

    recognition.onerror = (event) => {
      isListening = false;
      updateMicButton(false);
      let msg = `Speech recognition error: ${event.error}`;
      if (event.error === 'not-allowed' || event.error === 'service-not-allowed') {
        msg = 'Microphone permission denied. Allow microphone access in browser site settings.';
      } else if (event.error === 'no-speech') {
        msg = 'No speech detected. Activate microphone and try again.';
      }
      setTranscriptUI('Voice Error', 'badge-red', msg);
    };

    recognition.onend = () => {
      isListening = false;
      updateMicButton(false);
    };

    try {
      recognition.start();
    } catch (e) {
      isListening = false;
      updateMicButton(false);
      setTranscriptUI('Mic Error', 'badge-red', e.message || 'Failed to start microphone.');
    }
  }

  function stop() {
    if (recognition && isListening) {
      recognition.stop();
    }
    isListening = false;
    updateMicButton(false);
  }

  function init() {
    const toggleBtn = document.getElementById('btn-voice-toggle');
    const clearBtn = document.getElementById('btn-voice-clear');
    const runBtn = document.getElementById('btn-voice-exec-now');

    if (toggleBtn) {
      if (!isSupported()) {
        toggleBtn.title = 'Web Speech API unavailable in this browser';
      }
      toggleBtn.addEventListener('click', start);
    }
    if (clearBtn) {
      clearBtn.addEventListener('click', () => {
        document.getElementById('voice-transcript-bar').classList.add('hidden');
        lastRecognizedText = '';
      });
    }
    if (runBtn) {
      runBtn.addEventListener('click', () => {
        if (lastRecognizedText && window.NexusApp) {
          window.NexusApp.executeCommand(lastRecognizedText, 'voice', lastConfidence);
        }
      });
    }
  }

  return { init, speak, start, stop };
})();
