<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Chinese (Simplified) language strings for mod_vimigallery.
 *
 * Machine-drafted starter translation for functional and RTL/CJK testing.
 * Not a certified translation; refine via AMOS. English is the source of truth.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['addcomment'] = '添加评论';
$string['allcomments'] = '显示所有 {$a} 条评论';
$string['allowcomments'] = '允许对图进行评论';
$string['allowcomments_help'] = '启用后，具有评论权限的学员可以对画廊中的每张图进行评论。';
$string['arrange'] = '排列图';
$string['arrange_help'] = '拖动图的手柄以重新排序，或使用上/下箭头。隐藏你不想让学员看到的图。';
$string['author'] = '作者';
$string['backtogallery'] = '返回画廊';
$string['choosemap'] = '选择一张图...';
$string['comments'] = '评论';
$string['commentsdisabled'] = '此画廊未启用评论。';
$string['compare'] = '比较';
$string['compareleft'] = '左';
$string['compareright'] = '右';
$string['comparesolution'] = '与参考答案比较：{$a}';
$string['completioncomments'] = '学员必须发表评论：';
$string['completioncommentsgroup'] = '要求评论';
$string['completiondetail:comments'] = '至少发表 {$a} 条评论';
$string['coupledscroll'] = '同时滚动两张图';
$string['datafieldsource'] = '数据库字段';
$string['datafieldsource_help'] = '选择本课程中某个“数据库”活动的 ViMi Pad 字段。其条目将按该数据库的访问规则成为此画廊中的图。';
$string['displayheader'] = '显示';
$string['displaymode'] = '显示';
$string['displaymode_course'] = '在课程页面上（嵌入，无链接）';
$string['displaymode_help'] = '在课程页面上会像标签一样将画廊直接嵌入到区块中。在单独页面上会像页面资源一样显示链接和说明。';
$string['displaymode_page'] = '在单独页面上（链接和说明）';
$string['emptycomment'] = '评论为空。';
$string['enablecompare'] = '启用并排比较';
$string['enablecompare_help'] = '启用后，“比较”视图可让用户将两张图并排放置，查看它们有多相似。';
$string['error:commentlimit'] = '您的评论未被保存。您在此画廊中发表的评论数量已达到单人上限。';
$string['error:nomapfiles'] = '这些文件过大或不包含 ViMi Pad 图，因此无法显示：{$a}';
$string['error:viewneedspage'] = '课程页面上的图库不会被单独打开。请选择其他完成条件，或在单独的页面上显示该图库。';
$string['error:workingonlyvimipad'] = '当前状态下的图仅可通过ViMi Pad活动显示。若要进行测验，请选择参考答案或学习者的提交作品。';
$string['freshness'] = '时效';
$string['freshness_help'] = '实时会在每次查看画廊时读取当前条目。静态和快照会在你保存活动时存储当前图的副本；之后可在排列选项卡中刷新。';
$string['freshness_live'] = '实时（始终最新）';
$string['freshness_snapshot'] = '快照（已存储副本）';
$string['freshness_static'] = '静态（已存储副本）';
$string['invaliditem'] = '该图不属于此画廊。';
$string['itemslimited'] = '仅显示前 {$a} 张图。若要查看其他图，请在“排列图”页面上更改排序或隐藏图。';
$string['map'] = '图';
$string['mapn'] = '图 {$a}';
$string['modelsolution'] = '参考答案';
$string['modulename'] = 'ViMi 画廊';
$string['modulename_help'] = 'ViMi 画廊以只读方式显示一张或多张 ViMi Pad 图。学员可以滚动、缩放和全屏查看。';
$string['modulenameplural'] = 'ViMi 画廊';
$string['nodatafields'] = '本课程中没有 ViMi Pad 数据库字段';
$string['nomaps'] = '此画廊还没有图。';
$string['noquizzes'] = '本课程中没有测验';
$string['novimipads'] = '本课程中没有 ViMi Pad 活动';
$string['order'] = '顺序';
$string['pluginadministration'] = 'ViMi 画廊管理';
$string['pluginname'] = 'ViMi 画廊';
$string['privacy:metadata'] = '用户在图上撰写的评论会被存储。当画廊从其他活动实体化图时，所存储的副本也可能包含学员的作品及其姓名。';
$string['privacy:metadata:vimigallery_comment'] = '用户在画廊的图上发表的评论。';
$string['privacy:metadata:vimigallery_comment:content'] = '评论的文本。';
$string['privacy:metadata:vimigallery_comment:timecreated'] = '评论的发表时间。';
$string['privacy:metadata:vimigallery_comment:userid'] = '发表评论的用户。';
$string['privacy:metadata:vimigallery_item'] = '从其他活动实体化的图的副本，可能包含学员的作品。';
$string['privacy:metadata:vimigallery_item:authorname'] = '为图的作者显示的名称。';
$string['privacy:metadata:vimigallery_item:mapjson'] = '图的已存储副本。';
$string['privacy:metadata:vimigallery_item:sourceuserid'] = '副本所源自作品的学员。';
$string['privacy:metadata:vimigallery_item_user'] = '哪些学员为实体化的小组图作出了贡献。';
$string['privacy:metadata:vimigallery_item_user:userid'] = '为图作出贡献的学员。';
$string['profile'] = '配置';
$string['qtypesource'] = '测验';
$string['qtypesource_help'] = '选择本课程中的“测验”活动。其 ViMi Pad 题目的参考答案将成为此画廊中的图。参考答案仅对可评阅该测验的用户实时显示。';
$string['questionversion'] = '问题 {$a->question}，版本 {$a->version}';
$string['refreshkept'] = '部分图已被保留但未更新。这可能是因为您在源活动中没有查看这些图的权限，或者该活动中的图数量超过了图库一次能复制的上限。数量：{$a}';
$string['refreshsnapshot'] = '从来源刷新';
$string['reset:comments'] = '删除所有评论';
$string['reset:copies'] = '删除所有已存储的学习者图副本';
$string['showauthors'] = '显示作者姓名';
$string['showauthors_help'] = '启用后，与每张图一起存储的作者姓名将显示在其上方。';
$string['showtabs'] = '显示图/列表选项卡';
$string['showtabs_help'] = '启用后，查看者可以在图形视图和列表视图之间切换每张图。';
$string['similarity'] = '相似度：{$a}%';
$string['source_datafield'] = '某个“数据库”活动的字段';
$string['source_qtype'] = '某个“测验”活动（ViMi Pad 题目）';
$string['source_upload'] = '已上传的文件';
$string['source_vimipad'] = '某个 ViMi Pad 活动';
$string['sourcefiles'] = '图文件（JSON）';
$string['sourcefiles_help'] = '上传一个或多个导出为 JSON 文件的 ViMi Pad 图。每个文件成为画廊中的一张图。';
$string['sourceheader'] = '图';
$string['sourcemode'] = '显示';
$string['sourcemode_help'] = '参考答案：该活动的参考图，或测验中 ViMi Pad 问题的参考图。

学员提交：即学习者提交时的图。

当前状态下的图（仅来自 ViMi Pad 活动）：无论是否已提交，均显示图的当前状态。在小组模式下，每个小组的图将单独显示。与已提交的图不同，这些图在学员持续编辑时仍可发生变化。除非画廊设置为为每位学员保存一份副本，否则每位学员仅能看到其在 ViMi Pad 活动中可能看到的图。';
$string['sourcemode_reference'] = '参考答案';
$string['sourcemode_submissions'] = '学员提交';
$string['sourcemode_working'] = '当前状态下的图';
$string['sourcetype'] = '图来源';
$string['sourcetype_help'] = '已上传的文件：一个或多个导出的 JSON 图。某个“数据库”活动的字段：跨“数据库”活动各条目存储的 ViMi Pad 值。';
$string['vimigallery:addinstance'] = '添加新的 ViMi 画廊';
$string['vimigallery:comment'] = '在 ViMi 画廊中评论地图';
$string['vimigallery:manageitems'] = '策展 ViMi 画廊中的图';
$string['vimigallery:view'] = '查看 ViMi 画廊';
$string['vimipadsource'] = 'ViMi Pad 活动';
$string['vimipadsource_help'] = '选择本课程中的 ViMi Pad 活动。在提交模式下，其提交的图将按活动的访问规则成为画廊；在参考模式下，其参考答案将向评阅者显示。';
$string['visible'] = '可见';
$string['workingstate'] = '该图显示的是当前的工作版本';
