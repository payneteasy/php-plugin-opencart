<form action="<?php echo htmlspecialchars($button_continue_action, ENT_QUOTES, 'UTF-8'); ?>" method="post">
    <input type="hidden" name="payneteasy_token" value="<?php echo htmlspecialchars($start_token, ENT_QUOTES, 'UTF-8'); ?>" />
    <div class="buttons">
        <div class="right">
            <input type="submit" value="<?php echo htmlspecialchars($button_continue, ENT_QUOTES, 'UTF-8'); ?>" class="button" />
        </div>
    </div>
</form>
