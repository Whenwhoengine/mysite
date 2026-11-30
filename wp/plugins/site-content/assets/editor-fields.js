/**
 * mysite 內容欄位面板（區塊編輯器右側「文件」設定）。
 *
 * 取代 ACF 的欄位介面（ADR-017）：只用 WordPress 內附的腳本（wp.plugins、wp.editor、wp.components、wp.data），
 * 不需建置步驟。欄位值隨文章一起經 REST 儲存；格式不對時伺服器拒絕儲存，編輯器會顯示中文原因
 * （驗證規則在 includes/fields.php）。
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.plugins || ! wp.data || ! wp.element || ! wp.components ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useSelect = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;
	var components = wp.components;
	var Panel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	var blockEditor = wp.blockEditor || {};
	var MediaUpload = blockEditor.MediaUpload;
	var MediaUploadCheck = blockEditor.MediaUploadCheck;

	if ( ! Panel ) {
		return;
	}

	var TYPES = [ 'post', 'page', 'sc_video', 'sc_podcast' ];
	var PLUGIN = 'site-content-fields';
	var PANELS = [ 'site-content-video', 'site-content-podcast', 'site-content-common' ];

	function useFields() {
		var state = useSelect( function ( select ) {
			var editor = select( 'core/editor' );
			return {
				postType: editor.getCurrentPostType(),
				meta: editor.getEditedPostAttribute( 'meta' ) || {},
			};
		}, [] );
		var editPost = useDispatch( 'core/editor' ).editPost;
		function set( key, value ) {
			var next = Object.assign( {}, state.meta );
			next[ key ] = value;
			editPost( { meta: next } );
		}
		return { postType: state.postType, meta: state.meta, set: set };
	}

	// 欄位之間的間距（新版元件預設不帶下邊距）。
	function row( child ) {
		return el( 'div', { className: 'site-content-fields__row', style: { marginBottom: '16px' } }, child );
	}

	function text( fields, key, label, help, placeholder ) {
		return row( el( components.TextControl, {
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
			type: 'url',
			label: label,
			help: help,
			placeholder: placeholder || 'https://',
			value: typeof fields.meta[ key ] === 'string' ? fields.meta[ key ] : '',
			onChange: function ( value ) {
				fields.set( key, value );
			},
		} ) );
	}

	function duration( fields, label, help ) {
		var current = fields.meta.sc_duration_seconds;
		return row( el( components.TextControl, {
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
			type: 'number',
			min: 1,
			max: 86400,
			step: 1,
			label: label,
			help: help,
			value: typeof current === 'number' && current > 0 ? String( current ) : '',
			onChange: function ( value ) {
				var trimmed = String( value ).trim();
				if ( trimmed === '' ) {
					fields.set( 'sc_duration_seconds', 0 );
				} else if ( /^[0-9]{1,6}$/.test( trimmed ) ) {
					fields.set( 'sc_duration_seconds', parseInt( trimmed, 10 ) );
				}
			},
		} ) );
	}

	function toggle( fields, key, label, help ) {
		return row( el( components.ToggleControl, {
			__nextHasNoMarginBottom: true,
			label: label,
			help: help,
			checked: !! fields.meta[ key ],
			onChange: function ( value ) {
				fields.set( key, !! value );
			},
		} ) );
	}

	function AudioPicker( props ) {
		var fields = props.fields;
		var id = typeof fields.meta.sc_audio_attachment === 'number' ? fields.meta.sc_audio_attachment : 0;
		var media = useSelect(
			function ( select ) {
				return id > 0 ? select( 'core' ).getMedia( id, { context: 'view' } ) : null;
			},
			[ id ]
		);
		var name = '';
		if ( id > 0 ) {
			name = media && media.source_url ? decodeURIComponent( media.source_url.split( '/' ).pop() ) : '（編號 ' + id + '）';
		}
		var children = [
			el( 'p', { key: 'label', style: { margin: '0 0 8px', fontWeight: 600 } }, '音訊檔（媒體庫）' ),
			el( 'p', { key: 'current', style: { margin: '0 0 8px' } }, id > 0 ? '已選擇：' + name : '尚未選擇音訊檔。' ),
		];
		if ( MediaUpload && MediaUploadCheck ) {
			children.push(
				el(
					MediaUploadCheck,
					{ key: 'picker' },
					el( MediaUpload, {
						allowedTypes: [ 'audio' ],
						value: id > 0 ? id : undefined,
						onSelect: function ( item ) {
							fields.set( 'sc_audio_attachment', item && item.id ? parseInt( item.id, 10 ) : 0 );
						},
						render: function ( args ) {
							return el( components.Button, { variant: 'secondary', onClick: args.open }, id > 0 ? '更換音訊檔' : '選擇或上傳音訊檔' );
						},
					} )
				)
			);
		}
		if ( id > 0 ) {
			children.push(
				el(
					components.Button,
					{
						key: 'remove',
						variant: 'link',
						isDestructive: true,
						style: { marginLeft: '12px' },
						onClick: function () {
							fields.set( 'sc_audio_attachment', 0 );
						},
					},
					'移除音訊檔'
				)
			);
		}
		children.push(
			el(
				'p',
				{ key: 'help', className: 'components-base-control__help', style: { marginTop: '8px' } },
				'建議：上傳 mp3、m4a、wav 或 ogg 到媒體庫後選取（單檔上限 32MB）。若同時填寫下方網址，以媒體庫檔案為準。'
			)
		);
		return el( 'div', { style: { marginBottom: '16px' } }, children );
	}

	// 外掛面板預設是收合的；每次開啟編輯器時展開本外掛的面板，避免漏填影片網址或音訊。
	function useOpenPanels( postType ) {
		var openState = useSelect(
			function ( select ) {
				var editor = select( 'core/editor' );
				return PANELS.map( function ( name ) {
					return editor.isEditorPanelOpened ? editor.isEditorPanelOpened( PLUGIN + '/' + name ) : true;
				} );
			},
			[]
		);
		var toggle = useDispatch( 'core/editor' ).toggleEditorPanelOpened;
		wp.element.useEffect(
			function () {
				if ( ! toggle ) {
					return;
				}
				PANELS.forEach( function ( name, i ) {
					if ( ! openState[ i ] ) {
						toggle( PLUGIN + '/' + name );
					}
				} );
			},
			// 只在換內容型別（等於開啟編輯器）時執行一次；之後使用者收合就尊重使用者。
			// eslint-disable-next-line react-hooks/exhaustive-deps
			[ postType ]
		);
	}

	function SiteContentFields() {
		var fields = useFields();
		useOpenPanels( fields.postType );
		if ( TYPES.indexOf( fields.postType ) === -1 ) {
			return null;
		}
		var panels = [];
		if ( fields.postType === 'sc_video' ) {
			panels.push(
				el(
					Panel,
					{ key: 'video', name: 'site-content-video', title: '影片設定', className: 'site-content-fields' },
					text(
						fields,
						'sc_youtube_url',
						'YouTube 網址（發布前必填）',
						'貼上 YouTube 影片網址（youtube.com/watch?v=… 或 youtu.be/…）。主站以影片 ID 產生 youtube-nocookie 播放器，訪客點擊後才載入；不接受 iframe 原始碼。',
						'https://www.youtube.com/watch?v=xxxxxxxxxxx'
					),
					duration( fields, '片長（秒，選填）', '整數秒數，例如 4 分 5 秒填 245。' )
				)
			);
		}
		if ( fields.postType === 'sc_podcast' ) {
			panels.push(
				el(
					Panel,
					{ key: 'podcast', name: 'site-content-podcast', title: 'Podcast 音訊', className: 'site-content-fields' },
					el( AudioPicker, { fields: fields } ),
					text(
						fields,
						'sc_audio_url',
						'音訊網址（核准來源）',
						'只接受核准主機的 https 網址（未設定核准主機時只允許本 CMS 主機）。伺服器不會代為下載任意網址。'
					),
					duration( fields, '長度（秒，選填）', '整數秒數，例如 30 分鐘填 1800。' )
				)
			);
		}
		panels.push(
			el(
				Panel,
				{ key: 'common', name: 'site-content-common', title: '主站顯示', className: 'site-content-fields' },
				toggle( fields, 'sc_is_sample', '示例內容', '開啟後主站會標示「示例內容」。正式內容請關閉。' ),
				toggle( fields, 'sc_exclude', '不在主站公開', '開啟後即使已發布，也不會出現在主站與公開 API（例如暫時下架）。' )
			)
		);
		return el( Fragment, null, panels );
	}

	wp.plugins.registerPlugin( PLUGIN, { render: SiteContentFields } );
} )( window.wp );
