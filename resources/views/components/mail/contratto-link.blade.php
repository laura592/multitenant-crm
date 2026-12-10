@props(['url', 'due' => true])
{{-- Il link per firmare il contratto online, come quello del preventivo.
     Gli allegati restano: chi preferisce stamparlo e rimandarlo firmato a
     penna lo puo' ancora fare. --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:22px;border-collapse:collapse;">
	<tr>
		<td style="background:#020F30;color:#ffffff;padding:7px 12px;font-size:12px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;">
			Firma online
		</td>
	</tr>
	<tr>
		<td style="background:#ffffff;border:1px solid #e5e7eb;border-top:none;padding:16px 12px 18px;text-align:center;">
			<div style="font-size:13px;color:#374151;margin-bottom:14px;">
				{{ $due
					? 'Può scegliere il contratto e firmarlo direttamente dalla sua pagina riservata, anche dal telefono.'
					: 'Può firmare il contratto direttamente dalla sua pagina riservata, anche dal telefono.' }}
			</div>
			<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto;border-collapse:collapse;">
				<tr>
					<td style="background:#020F30;border:1px solid #020F30;">
						<a href="{{ $url }}" target="_blank" style="display:block;padding:13px 26px;font-size:15px;font-weight:700;text-decoration:none;text-align:center;color:#ffffff;">
							{{ $due ? 'Scegli e firma il contratto' : 'Firma il contratto' }}
						</a>
					</td>
				</tr>
			</table>
			<div style="font-size:12px;color:#6b7280;margin-top:14px;">
				Se preferisce, può ancora stampare il contratto allegato e rimandarcelo firmato.
			</div>
		</td>
	</tr>
</table>
