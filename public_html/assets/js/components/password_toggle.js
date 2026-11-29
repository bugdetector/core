$(function () {
    $(document).on("click", ".password-toggle", function () {
        let button = $(this);
        let input = button.closest(".position-relative").find("input");
        let icon = button.find("i");
        if (input.attr("type") === "password") {
            input.attr("type", "text");
            icon.removeClass("fa-eye").addClass("fa-eye-slash");
        } else {
            input.attr("type", "password");
            icon.removeClass("fa-eye-slash").addClass("fa-eye");
        }
    });
});
