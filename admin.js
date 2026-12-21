// Admin UI helpers (external file so the strict Content-Security-Policy stays on)
document.addEventListener("submit", function (event) {
    var message = event.target.getAttribute("data-confirm");
    if (message && !window.confirm(message)) {
        event.preventDefault();
    }
});

document.addEventListener("DOMContentLoaded", function () {
    var button = document.getElementById("menuBtn");
    var sidebar = document.getElementById("sidebar");
    if (button && sidebar) {
        button.addEventListener("click", function () { sidebar.classList.toggle("open"); });
    }
});
