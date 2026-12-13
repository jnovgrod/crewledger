<?php
/** @var array $_ */
?>
<div id="app-content">
	<div class="cl-root" style="padding:40px 20px;max-width:640px">
		<h2><?php p($_['title']); ?></h2>
		<p><?php p($_['message']); ?></p>
		<p><a href="<?php p($_['back']); ?>"><?php p($l->t('Back to the CrewLedger office')); ?></a></p>
	</div>
</div>
