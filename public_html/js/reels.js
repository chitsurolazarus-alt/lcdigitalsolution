/* Service videos: they load and play (without sound) only while you can see them. */
document.querySelectorAll(".reel").forEach((f) => {
  const v = f.querySelector("video"), b = f.querySelector("button"), calm = matchMedia("(prefers-reduced-motion: reduce)").matches; let held = calm;
  const show = () => { b.setAttribute("aria-label", v.paused ? "Play the video" : "Pause the video"); b.classList.toggle("on", !v.paused); };
  const play = () => { if (!v.src) v.src = v.dataset.src; v.play().catch(() => {}); };
  v.addEventListener("play", show); v.addEventListener("pause", show); show();
  const flip = () => { if (v.paused) { held = false; play(); } else { held = true; v.pause(); } };
  b.addEventListener("click", flip); v.addEventListener("click", flip);
  new IntersectionObserver((e) => { if (e[0].isIntersecting) { if (!held) play(); } else if (!v.paused) v.pause(); }, { threshold: 0.35 }).observe(f);
});
