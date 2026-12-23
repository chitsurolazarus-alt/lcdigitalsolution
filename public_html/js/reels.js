/* Service videos: they play without sound while you can see them. Tap one and it starts again with sound. */
(() => {
  const all = [...document.querySelectorAll(".reel")].map((f) => {
    const v = f.querySelector("video"), b = f.querySelector("button"), calm = matchMedia("(prefers-reduced-motion: reduce)").matches; let held = calm;
    const s = document.createElement("button"); s.type = "button"; s.className = "snd"; f.append(s); b.classList.add("pp");
    const show = () => { b.setAttribute("aria-label", v.paused ? "Play the video" : "Pause the video"); b.classList.toggle("on", !v.paused); s.classList.toggle("on", !v.muted); s.textContent = v.muted ? "Tap for sound" : "Sound on"; s.setAttribute("aria-label", v.muted ? "Play with sound" : "Turn the sound off"); };
    const play = () => { if (!v.src) v.src = v.dataset.src; return v.play().catch(() => {}); };
    const quiet = () => { v.muted = true; };
    const sound = () => { if (v.muted) { all.forEach((o) => o.v !== v && o.quiet()); v.muted = false; v.volume = 1; held = false; play(); try { v.currentTime = 0; } catch (e) {} } else quiet(); };
    ["play", "pause", "volumechange"].forEach((e) => v.addEventListener(e, show)); show();
    b.addEventListener("click", () => { if (v.paused) { held = false; play(); } else { held = true; v.pause(); } });
    v.addEventListener("click", sound); s.addEventListener("click", sound);
    new IntersectionObserver((e) => { if (e[0].isIntersecting) { if (!held) play(); } else { quiet(); if (!v.paused) v.pause(); } }, { threshold: 0.35 }).observe(f);
    return { v, quiet };
  });
})();
