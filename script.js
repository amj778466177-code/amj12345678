function showForm(formId, element) {
    // إخفاء كافة النماذج
    document.getElementById('login-form').classList.add('hidden');
    document.getElementById('register-form').classList.add('hidden');

    // إزالة الحالة النشطة من الأزرار
    const buttons = document.querySelectorAll('.tab-btn');
    buttons.forEach(btn => btn.classList.remove('active'));

    // عرض النموذج المطلوب وتنشيط الزر
    document.getElementById(formId).classList.remove('hidden');
    element.classList.add('active');
}
