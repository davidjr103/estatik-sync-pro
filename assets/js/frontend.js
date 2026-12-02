(function () {
    function formatChecked(diffSeconds) {
        var minute = 60;
        var hour = 3600;
        var day = 86400;
        var week = 604800;
        var month = 2592000;
        var year = 31536000;
        var count;

        if (diffSeconds < minute) {
            diffSeconds = minute;
        }

        if (diffSeconds < hour) {
            count = Math.floor(diffSeconds / minute);
            return 'Checked ' + count + ' minute' + (count === 1 ? '' : 's') + ' ago';
        }

        if (diffSeconds < day) {
            count = Math.floor(diffSeconds / hour);
            return 'Checked ' + count + ' hr' + (count === 1 ? '' : 's') + ' ago';
        }

        if (diffSeconds < week) {
            count = Math.floor(diffSeconds / day);
            return 'Checked ' + count + ' day' + (count === 1 ? '' : 's') + ' ago';
        }

        if (diffSeconds < month) {
            count = Math.floor(diffSeconds / week);
            return 'Checked ' + count + ' week' + (count === 1 ? '' : 's') + ' ago';
        }

        if (diffSeconds < year) {
            count = Math.floor(diffSeconds / month);
            return 'Checked ' + count + ' month' + (count === 1 ? '' : 's') + ' ago';
        }

        count = Math.floor(diffSeconds / year);
        return 'Checked ' + count + ' year' + (count === 1 ? '' : 's') + ' ago';
    }

    function updateNode(node) {
        if (!node) {
            return;
        }

        var unix = parseInt(node.getAttribute('data-esp-unix'), 10);
        if (!unix) {
            return;
        }

        var now = Math.floor(Date.now() / 1000);
        var diff = now - unix;
        if (diff < 0) {
            diff = 0;
        }

        node.textContent = formatChecked(diff);
    }

    function updateAll() {
        var nodes = document.querySelectorAll('.esp-last-checked-live[data-esp-unix]');
        for (var i = 0; i < nodes.length; i += 1) {
            updateNode(nodes[i]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', updateAll);
    } else {
        updateAll();
    }

    window.setInterval(updateAll, 60000);
}());
