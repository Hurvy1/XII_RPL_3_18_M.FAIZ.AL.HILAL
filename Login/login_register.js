(function () {
    const container = document.getElementById('authContainer');
    const toRegister = document.getElementById('toRegister');
    const toLogin = document.getElementById('toLogin');

    if (toRegister) {
        toRegister.addEventListener('click', function () {
            container.classList.add('active');
        });
    }

    if (toLogin) {
        toLogin.addEventListener('click', function () {
            container.classList.remove('active');
        });
    }
})();


