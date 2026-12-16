<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
?>
<div id="joplinnc-app">
	<div id="joplinnc-content" class="joplinnc-phase0">
		<h2>JoplinNC</h2>
		<p class="joplinnc-hint">Phase 0: connection to Joplin Server. Nothing is written to Joplin Server.</p>

		<form id="joplinnc-form" autocomplete="off">
			<label for="joplinnc-url">Joplin Server URL</label>
			<input id="joplinnc-url" name="serverUrl" type="url" placeholder="https://joplin.example.com" required>

			<label for="joplinnc-email">E-mail</label>
			<input id="joplinnc-email" name="email" type="email" required>

			<label for="joplinnc-password">Password</label>
			<input id="joplinnc-password" name="password" type="password" autocomplete="new-password">
			<p class="joplinnc-hint" id="joplinnc-password-hint" hidden>A password is stored. Leave empty to keep it.</p>

			<div class="joplinnc-buttons">
				<button type="submit" class="primary">Save and test</button>
				<button type="button" id="joplinnc-test" hidden>Test again</button>
				<button type="button" id="joplinnc-forget" hidden>Forget connection</button>
			</div>
		</form>

		<div id="joplinnc-result" aria-live="polite"></div>
	</div>
</div>
