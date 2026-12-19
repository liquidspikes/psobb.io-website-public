<?php
/**
 * PSOBB Portal Module: Bank Vault & Storage Swapping
 */
$existing_slots = $existing_slots ?? [0];
?>
                <div class="character-slots-bar">
                    <?php foreach ($existing_slots as $idx => $slot): ?>
                        <button class="dl-btn slot-btn<?= $idx === 0 ? ' active' : '' ?>"
                            onclick="switchCharSlot(<?= $slot ?>)"
                            data-slot="<?= $slot ?>"><?= sprintf(__('Character %d'), $slot + 1) ?></button>
                    <?php endforeach; ?>
                </div>
                <div
                    style="border: 1px solid rgba(0, 255, 255, 0.15); background: rgba(0, 10, 20, 0.5); padding: 1.25rem; border-radius: 10px; margin-bottom: 1.25rem;">
                    <div class="switch-container" style="margin-bottom: 10px;">
                        <div class="switch-label-block">
                            <h4><?= __('Auto-Bank Pickups (Blue Burst)') ?></h4>
                            <p><?= __('Automatically route floor pickups to your character\'s own bank once your inventory reaches 29+ items. Off by default; also toggleable in-game with $autobank.') ?>
                            </p>
                        </div>
                        <label class="switch">
                            <input type="checkbox" id="bank-auto-bank-toggle" data-auto-bank-toggle onchange="toggleAutoBankPref(this)">
                            <span class="slider"></span>
                        </label>
                    </div>
                    <div data-auto-bank-status style="margin-bottom: 8px; font-size: 0.82rem; display: none;"></div>
                    <ul style="margin: 0; padding-left: 18px; font-size: 0.78rem; color: #aaa; line-height: 1.45;">
                        <li><?= __('29+ items threshold: triggers at 29+ inventory items with your character\'s own bank selected (shared bank, Battle/Challenge mode, Meseta, and items joining an existing inventory stack still pick up normally).') ?></li>
                        <li><?= __('Full bank or stack: falls back cleanly to a normal inventory pick-up—no items are lost.') ?></li>
                        <li><?= __('Quest items: items routed to your bank may need to be withdrawn at the bank counter if a quest checks your inventory.') ?></li>
                    </ul>
                </div>
                <div
                    style="border: 1px solid rgba(0, 255, 255, 0.15); background: rgba(0, 10, 20, 0.5); padding: 1.5rem; border-radius: 10px;">
                    <div class="item-grid-title" style="flex-wrap:wrap; gap:10px; margin-bottom:1rem;">
                        <span style="display:inline-flex; align-items:center; gap:8px; color:#00ffff;"><i class="fas fa-vault" style="font-size:0.95rem;"></i> <?= __('Bank Vault') ?></span>
                        <span style="display:flex; gap:12px; align-items:center; flex-wrap:wrap;">
                            <span style="font-size:0.85rem; color:#aaa; font-family:'Share Tech Mono', monospace;"
                                id="viewer-bank-count">0 items</span>
                            <span style="font-size:0.9rem; color:#ffaa00; font-family:'Share Tech Mono', monospace;"
                                id="viewer-bank-meseta">0 Meseta</span>
                        </span>
                    </div>
                    <div style="display:flex; gap:10px; margin-bottom:15px; flex-wrap:wrap;">
                        <select id="viewer-bank-select"
                            style="flex:1; min-width:180px; padding: 10px; background: rgba(0,0,0,0.5); color: #fff; border: 1px solid rgba(0,255,255,0.3); border-radius: 4px; font-family:'Share Tech Mono', monospace; box-sizing: border-box;">
                            <?php foreach ($existing_slots as $slot): ?>
                                <option value="<?= $slot ?>"><?= sprintf(__('Slot %d Character Bank'), $slot + 1) ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="-1"><?= __('Shared Bank') ?></option>
                        </select>
                        <button id="viewer-btn-swap-bank" onclick="triggerBankSwap()" class="dl-btn"
                            style="border-color:#00ffff; background:rgba(0,255,255,0.1); color:#00ffff; font-family:'Share Tech Mono', monospace; font-weight:bold; padding:10px 20px;"><i
                                class="fas fa-arrows-rotate"></i> <?= __('Swap Bank in Game') ?></button>
                    </div>
                    <div id="bank-swap-result-msg"
                        style="margin-bottom:12px; font-weight:bold; display:none; font-size:0.85rem;"></div>
                    <div style="margin-bottom:15px;">
                        <input type="text" id="viewer-bank-search" placeholder="<?= __('Search bank items...') ?>"
                            style="width:100%; padding:10px; background:rgba(0,0,0,0.5); border:1px solid rgba(0,255,255,0.3); color:#fff; border-radius:4px; font-size:0.9rem; box-sizing:border-box;">
                    </div>
                    <div class="bank-grid-box" id="viewer-bank-grid"></div>
                </div>
