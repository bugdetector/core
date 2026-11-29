$(function () {
    $(document).on("click", ".captcha-refresh", function () {
        let image = $(this).parents(".input_widget").find(".captcha-image");
        fetch(`${root}/captcha/generateCaptchaImage`, {
            cache: "no-store",
            credentials: "same-origin"
        })
            .then((response) => response.blob())
            .then((data) => {
                let prevUrl = image.data("blobUrl");
                if (prevUrl) {
                    URL.revokeObjectURL(prevUrl);
                }
                let imageUrl = URL.createObjectURL(data);
                image.data("blobUrl", imageUrl);
                image.attr('src', imageUrl);
            });
    }).on("input", ".captcha-input", function () {
        $(this).val(this.value.toLocaleUpperCase());
    });
});
