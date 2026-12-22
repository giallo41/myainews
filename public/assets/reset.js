"use strict";
const form = document.getElementById("reset");
if (form) {
  const notice = document.getElementById("notice");
  const submit = form.querySelector("button");
  form.onsubmit = async (event) => {
    event.preventDefault();
    submit.disabled = true;
    try {
      const response = await fetch("api/password.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          recovery: true,
          current: document.getElementById("code").value,
          password: document.getElementById("new").value,
          confirm: document.getElementById("confirm").value,
        }),
      });
      const data = await response.json();
      if (!response.ok || !data.changed)
        throw new Error(data.error || "다시 시도하세요.");
      form.reset();
      form.hidden = true;
      notice.className = "";
      notice.textContent = "변경을 완료했습니다. 새 비밀번호로 로그인하세요.";
    } catch (error) {
      notice.className = "error";
      notice.textContent = error.message;
    } finally {
      submit.disabled = false;
    }
  };
}
