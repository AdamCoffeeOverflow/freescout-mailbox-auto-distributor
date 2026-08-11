(function ($) {
    'use strict';

    var namespace = '.mailboxAutoDistributor';

    function toggle() {
        var enabled = $("input[name='mad_enabled']:checked").length > 0;
        $('#mad_settings_block').toggleClass('hidden', !enabled);
        $('#mad_users_block').toggleClass('hidden', !enabled);
    }

    $(function () {
        var $toggle = $("input[name='mad_enabled']");
        if (!$toggle.length) {
            return;
        }

        toggle();
        $(document)
            .off('change' + namespace, "input[name='mad_enabled']")
            .on('change' + namespace, "input[name='mad_enabled']", toggle);
    });
})(jQuery);
