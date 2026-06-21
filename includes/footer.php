    </main>

    <?php $showSiteFooter = $showSiteFooter ?? true; ?>
    <?php if ($showSiteFooter): ?>
        <footer class="site-footer">
            <p>&copy; <?= date('Y') ?> GlamBook. All rights reserved.</p>
        </footer>
    <?php endif; ?>

    <?php $scriptVersion = (string) (@filemtime(__DIR__ . '/../assets/js/main.js') ?: time()); ?>
    <script src="<?= e(app_url('assets/js/main.js?v=' . $scriptVersion)) ?>"></script>
</body>
</html>
